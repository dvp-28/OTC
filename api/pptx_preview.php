<?php
/**
 * Visual PPTX Layout & Coordinate Extractor
 * Parses slide order, dimensions, theme colors, master/layout placeholders & logos,
 * positioned shapes, lines, text runs, tables, and embedded images for 1:1 browser rendering.
 */

function pptx_resolve_zip_path(string $baseXmlPath, string $relTarget): string {
    $relTarget = str_replace('\\', '/', $relTarget);
    if (str_starts_with($relTarget, '/')) {
        return ltrim($relTarget, '/');
    }
    $dir = dirname($baseXmlPath);
    $parts = ($dir === '.' || $dir === '') ? [] : explode('/', $dir);
    foreach (explode('/', $relTarget) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') {
            array_pop($parts);
        } else {
            $parts[] = $seg;
        }
    }
    return implode('/', $parts);
}

function pptx_load_rels(ZipArchive $zip, string $xmlPath): array {
    $dir = dirname($xmlPath);
    $file = basename($xmlPath);
    $relsPath = ($dir === '.' || $dir === '' ? '' : $dir . '/') . '_rels/' . $file . '.rels';
    $raw = $zip->getFromName($relsPath);
    $map = [];
    if ($raw === false) return $map;
    $doc = new DOMDocument();
    if (@$doc->loadXML($raw)) {
        foreach ($doc->getElementsByTagName('Relationship') as $rel) {
            $id = $rel->getAttribute('Id');
            $target = $rel->getAttribute('Target');
            $type = $rel->getAttribute('Type');
            if ($id !== '' && $target !== '') {
                $map[$id] = [
                    'target' => pptx_resolve_zip_path($xmlPath, $target),
                    'type' => $type,
                    'external' => ($rel->getAttribute('TargetMode') === 'External')
                ];
            }
        }
    }
    return $map;
}

function pptx_parse_theme_colors(ZipArchive $zip): array {
    $colors = [
        'dk1' => '#000000', 'lt1' => '#FFFFFF',
        'dk2' => '#1F2937', 'lt2' => '#F3F4F6',
        'accent1' => '#C4501A', 'accent2' => '#FFFFFF',
        'accent3' => '#5B6670', 'accent4' => '#22272E',
        'accent5' => '#E8EDF0', 'accent6' => '#C4501A',
    ];
    $raw = $zip->getFromName('ppt/theme/theme1.xml');
    if ($raw === false) return $colors;
    $doc = new DOMDocument();
    if (!@$doc->loadXML($raw)) return $colors;
    $nsA = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    $schemes = $doc->getElementsByTagNameNS($nsA, 'clrScheme');
    if ($schemes->length > 0) {
        $scheme = $schemes->item(0);
        foreach ($scheme->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) continue;
            $key = $child->localName;
            foreach ($child->childNodes as $clrNode) {
                if ($clrNode->nodeType !== XML_ELEMENT_NODE) continue;
                if ($clrNode->localName === 'srgbClr') {
                    $val = $clrNode->getAttribute('val');
                    if (preg_match('/^[0-9A-Fa-f]{6}$/', $val)) {
                        $colors[$key] = '#' . strtoupper($val);
                    }
                } elseif ($clrNode->localName === 'sysClr') {
                    $val = $clrNode->getAttribute('lastClr') ?: $clrNode->getAttribute('val');
                    if (preg_match('/^[0-9A-Fa-f]{6}$/', $val)) {
                        $colors[$key] = '#' . strtoupper($val);
                    }
                }
            }
        }
    }
    $colors['tx1'] = $colors['dk1'];
    $colors['bg1'] = $colors['lt1'];
    $colors['tx2'] = $colors['dk2'];
    $colors['bg2'] = $colors['lt2'];
    return $colors;
}

function pptx_apply_color_mods(string $hex, DOMElement $clrNode): string {
    $hex = ltrim($hex, '#');
    if (strlen($hex) !== 6) return '#' . $hex;
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));

    foreach ($clrNode->childNodes as $mod) {
        if ($mod->nodeType !== XML_ELEMENT_NODE) continue;
        $val = (int)$mod->getAttribute('val');
        $factor = $val / 100000.0;
        if ($mod->localName === 'tint') {
            $r = (int)round($r + (255 - $r) * (1 - $factor));
            $g = (int)round($g + (255 - $g) * (1 - $factor));
            $b = (int)round($b + (255 - $b) * (1 - $factor));
        } elseif ($mod->localName === 'shade') {
            $r = (int)round($r * $factor);
            $g = (int)round($g * $factor);
            $b = (int)round($b * $factor);
        } elseif ($mod->localName === 'lumMod') {
            $r = (int)min(255, max(0, round($r * $factor)));
            $g = (int)min(255, max(0, round($g * $factor)));
            $b = (int)min(255, max(0, round($b * $factor)));
        } elseif ($mod->localName === 'lumOff') {
            $off = (int)round(255 * $factor);
            $r = (int)min(255, max(0, $r + $off));
            $g = (int)min(255, max(0, $g + $off));
            $b = (int)min(255, max(0, $b + $off));
        }
    }
    return sprintf('#%02X%02X%02X', max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $b)));
}

function pptx_resolve_color(?DOMElement $container, array $themeColors): ?string {
    if (!$container) return null;
    foreach ($container->childNodes as $node) {
        if ($node->nodeType !== XML_ELEMENT_NODE) continue;
        if ($node->localName === 'srgbClr') {
            $val = $node->getAttribute('val');
            if (preg_match('/^[0-9A-Fa-f]{6}$/', $val)) {
                return pptx_apply_color_mods('#' . strtoupper($val), $node);
            }
        } elseif ($node->localName === 'schemeClr') {
            $val = $node->getAttribute('val');
            if (isset($themeColors[$val])) {
                return pptx_apply_color_mods($themeColors[$val], $node);
            }
        }
    }
    return null;
}

function pptx_first_child_by_name(DOMElement $parent, string $localName): ?DOMElement {
    foreach ($parent->childNodes as $child) {
        if ($child->nodeType === XML_ELEMENT_NODE && $child->localName === $localName) {
            return $child;
        }
    }
    return null;
}

function pptx_extract_xfrm(DOMElement $spPr, float $slideCx, float $slideCy, bool $allowZeroDim = false): ?array {
    $xfrm = pptx_first_child_by_name($spPr, 'xfrm');
    if (!$xfrm) return null;
    $off = pptx_first_child_by_name($xfrm, 'off');
    $ext = pptx_first_child_by_name($xfrm, 'ext');
    if (!$off || !$ext) return null;
    $x = (float)$off->getAttribute('x');
    $y = (float)$off->getAttribute('y');
    $cx = (float)$ext->getAttribute('cx');
    $cy = (float)$ext->getAttribute('cy');
    if (!$allowZeroDim && ($cx <= 0 || $cy <= 0)) return null;
    if ($cx <= 0 && $cy <= 0) return null;
    return [
        'x' => round(($x / $slideCx) * 100, 3),
        'y' => round(($y / $slideCy) * 100, 3),
        'w' => round(($cx / $slideCx) * 100, 3),
        'h' => round(($cy / $slideCy) * 100, 3),
    ];
}

function pptx_extract_bg(DOMDocument $doc, array $themeColors): ?string {
    $nsP = 'http://schemas.openxmlformats.org/presentationml/2006/main';
    $bgs = $doc->getElementsByTagNameNS($nsP, 'bg');
    if ($bgs->length === 0) return null;
    $bg = $bgs->item(0);
    $bgPr = pptx_first_child_by_name($bg, 'bgPr');
    if ($bgPr) {
        $solid = pptx_first_child_by_name($bgPr, 'solidFill');
        if ($solid) {
            return pptx_resolve_color($solid, $themeColors);
        }
    }
    $bgRef = pptx_first_child_by_name($bg, 'bgRef');
    if ($bgRef) {
        return pptx_resolve_color($bgRef, $themeColors);
    }
    return null;
}

function pptx_extract_placeholders(DOMElement $container, array $themeColors, float $slideCx, float $slideCy): array {
    $phMap = [];
    foreach ($container->childNodes as $node) {
        if ($node->nodeType !== XML_ELEMENT_NODE || $node->localName !== 'sp') continue;
        $nvSpPr = pptx_first_child_by_name($node, 'nvSpPr');
        $nvPr = $nvSpPr ? pptx_first_child_by_name($nvSpPr, 'nvPr') : null;
        $ph = $nvPr ? pptx_first_child_by_name($nvPr, 'ph') : null;
        if (!$ph) continue;

        $idx = $ph->getAttribute('idx');
        $type = $ph->getAttribute('type');

        $spPr = pptx_first_child_by_name($node, 'spPr');
        $box = $spPr ? pptx_extract_xfrm($spPr, $slideCx, $slideCy) : null;

        $defaultAlign = 'l';
        $defaultSz = 0;
        $defaultBold = false;
        $defaultColor = null;
        $vAlign = 'top';

        $txBody = pptx_first_child_by_name($node, 'txBody');
        if ($txBody) {
            $bodyPr = pptx_first_child_by_name($txBody, 'bodyPr');
            if ($bodyPr) {
                $anc = $bodyPr->getAttribute('anchor');
                if ($anc === 'ctr') $vAlign = 'center';
                elseif ($anc === 'b') $vAlign = 'bottom';
            }
            $lstStyle = pptx_first_child_by_name($txBody, 'lstStyle');
            $lvl1 = $lstStyle ? pptx_first_child_by_name($lstStyle, 'lvl1pPr') : null;
            if ($lvl1) {
                if ($lvl1->getAttribute('algn')) $defaultAlign = $lvl1->getAttribute('algn');
                $defRPr = pptx_first_child_by_name($lvl1, 'defRPr');
                if ($defRPr) {
                    if ($defRPr->getAttribute('sz')) $defaultSz = ((int)$defRPr->getAttribute('sz')) / 100.0;
                    if ($defRPr->getAttribute('b') === '1') $defaultBold = true;
                    $solid = pptx_first_child_by_name($defRPr, 'solidFill');
                    if ($solid) $defaultColor = pptx_resolve_color($solid, $themeColors);
                }
            }
        }

        $info = [
            'box' => $box,
            'align' => $defaultAlign,
            'sz' => $defaultSz,
            'bold' => $defaultBold,
            'color' => $defaultColor,
            'valign' => $vAlign,
        ];
        if ($idx !== '') $phMap['idx:' . $idx] = $info;
        if ($type !== '') $phMap['type:' . $type] = $info;
    }
    return $phMap;
}

function pptx_collect_nodes(
    DOMElement $container,
    array $rels,
    array $themeColors,
    float $slideCx,
    float $slideCy,
    ZipArchive $zip,
    array &$mediaMap,
    bool $skipPlaceholders = false,
    array $phMap = []
): array {
    $elements = [];
    foreach ($container->childNodes as $node) {
        if ($node->nodeType !== XML_ELEMENT_NODE) continue;
        $lname = $node->localName;

        if ($lname === 'grpSp') {
            $sub = pptx_collect_nodes($node, $rels, $themeColors, $slideCx, $slideCy, $zip, $mediaMap, $skipPlaceholders, $phMap);
            foreach ($sub as $el) $elements[] = $el;
            continue;
        }

        if ($lname === 'pic') {
            $spPr = pptx_first_child_by_name($node, 'spPr');
            $box = $spPr ? pptx_extract_xfrm($spPr, $slideCx, $slideCy) : null;
            $blipFill = pptx_first_child_by_name($node, 'blipFill');
            $blip = $blipFill ? pptx_first_child_by_name($blipFill, 'blip') : null;
            if ($box && $blip) {
                $rId = $blip->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'embed')
                    ?: $blip->getAttribute('r:embed');
                if ($rId && isset($rels[$rId]) && !$rels[$rId]['external']) {
                    $mediaPath = $rels[$rId]['target'];
                    if (!isset($mediaMap[$mediaPath])) {
                        $rawImg = $zip->getFromName($mediaPath);
                        if ($rawImg !== false && strlen($rawImg) <= 2 * 1024 * 1024) {
                            $mExt = strtolower(pathinfo($mediaPath, PATHINFO_EXTENSION));
                            $mimeMap = [
                                'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                                'png' => 'image/png', 'gif' => 'image/gif',
                                'webp' => 'image/webp', 'svg' => 'image/svg+xml'
                            ];
                            if (isset($mimeMap[$mExt])) {
                                $mediaMap[$mediaPath] = 'data:' . $mimeMap[$mExt] . ';base64,' . base64_encode($rawImg);
                            }
                        }
                    }
                    if (isset($mediaMap[$mediaPath])) {
                        $elements[] = [
                            'kind' => 'image',
                            'x' => $box['x'], 'y' => $box['y'], 'w' => $box['w'], 'h' => $box['h'],
                            'media_key' => $mediaPath
                        ];
                    }
                }
            }
            continue;
        }

        if ($lname === 'graphicFrame') {
            $xfrmNode = pptx_first_child_by_name($node, 'xfrm');
            $box = null;
            if ($xfrmNode) {
                $off = pptx_first_child_by_name($xfrmNode, 'off');
                $ext = pptx_first_child_by_name($xfrmNode, 'ext');
                if ($off && $ext) {
                    $cx = (float)$ext->getAttribute('cx');
                    $cy = (float)$ext->getAttribute('cy');
                    if ($cx > 0 && $cy > 0) {
                        $box = [
                            'x' => round(((float)$off->getAttribute('x') / $slideCx) * 100, 3),
                            'y' => round(((float)$off->getAttribute('y') / $slideCy) * 100, 3),
                            'w' => round(($cx / $slideCx) * 100, 3),
                            'h' => round(($cy / $slideCy) * 100, 3),
                        ];
                    }
                }
            }
            $nsA = 'http://schemas.openxmlformats.org/drawingml/2006/main';
            $tbls = $node->getElementsByTagNameNS($nsA, 'tbl');
            if ($box && $tbls->length > 0) {
                $tbl = $tbls->item(0);
                $rows = [];
                foreach ($tbl->childNodes as $tr) {
                    if ($tr->nodeType !== XML_ELEMENT_NODE || $tr->localName !== 'tr') continue;
                    $cells = [];
                    foreach ($tr->childNodes as $tc) {
                        if ($tc->nodeType !== XML_ELEMENT_NODE || $tc->localName !== 'tc') continue;
                        $txt = '';
                        foreach ($tc->getElementsByTagNameNS($nsA, 't') as $tNode) {
                            $txt .= $tNode->textContent;
                        }
                        $tcPr = pptx_first_child_by_name($tc, 'tcPr');
                        $tcFill = $tcPr ? pptx_resolve_color(pptx_first_child_by_name($tcPr, 'solidFill'), $themeColors) : null;
                        $cells[] = ['text' => trim($txt), 'fill' => $tcFill];
                    }
                    if (!empty($cells)) $rows[] = $cells;
                }
                if (!empty($rows)) {
                    $elements[] = [
                        'kind' => 'table',
                        'x' => $box['x'], 'y' => $box['y'], 'w' => $box['w'], 'h' => $box['h'],
                        'rows' => $rows
                    ];
                }
            }
            continue;
        }

        if ($lname === 'sp') {
            $nvSpPr = pptx_first_child_by_name($node, 'nvSpPr');
            $nvPr = $nvSpPr ? pptx_first_child_by_name($nvSpPr, 'nvPr') : null;
            $phNode = $nvPr ? pptx_first_child_by_name($nvPr, 'ph') : null;
            if ($skipPlaceholders && $phNode) {
                continue;
            }

            $phMeta = null;
            if ($phNode && !empty($phMap)) {
                $phIdx = $phNode->getAttribute('idx');
                $phType = $phNode->getAttribute('type');
                if ($phIdx !== '' && isset($phMap['idx:' . $phIdx])) {
                    $phMeta = $phMap['idx:' . $phIdx];
                } elseif ($phType !== '' && isset($phMap['type:' . $phType])) {
                    $phMeta = $phMap['type:' . $phType];
                }
            }

            $spPr = pptx_first_child_by_name($node, 'spPr');
            $prstGeom = $spPr ? pptx_first_child_by_name($spPr, 'prstGeom') : null;
            $shapeType = $prstGeom ? $prstGeom->getAttribute('prst') : 'rect';
            $isLine = ($shapeType === 'line');

            $box = $spPr ? pptx_extract_xfrm($spPr, $slideCx, $slideCy, $isLine) : null;
            if (!$box && $phMeta && !empty($phMeta['box'])) {
                $box = $phMeta['box'];
            }
            if (!$box) continue;

            // Fill color
            $fill = null;
            $hasNoFill = $spPr && (bool)pptx_first_child_by_name($spPr, 'noFill');
            if (!$hasNoFill && $spPr) {
                $solidFill = pptx_first_child_by_name($spPr, 'solidFill');
                if ($solidFill) {
                    $fill = pptx_resolve_color($solidFill, $themeColors);
                } else {
                    $styleNode = pptx_first_child_by_name($node, 'style');
                    $fillRef = $styleNode ? pptx_first_child_by_name($styleNode, 'fillRef') : null;
                    if ($fillRef && (int)$fillRef->getAttribute('idx') > 0) {
                        $fill = pptx_resolve_color($fillRef, $themeColors);
                    }
                }
            }

            // Border / Line stroke
            $borderColor = null;
            $borderWidth = 0;
            $ln = $spPr ? pptx_first_child_by_name($spPr, 'ln') : null;
            if ($ln && !pptx_first_child_by_name($ln, 'noFill')) {
                $lnSolid = pptx_first_child_by_name($ln, 'solidFill');
                if ($lnSolid) {
                    $borderColor = pptx_resolve_color($lnSolid, $themeColors);
                    $wEmu = (int)$ln->getAttribute('w');
                    $borderWidth = $wEmu > 0 ? max(1, round($wEmu / 12700, 1)) : 1;
                }
            }

            // Style fallback font color
            $styleFontColor = null;
            $styleNode = pptx_first_child_by_name($node, 'style');
            if ($styleNode) {
                $fontRef = pptx_first_child_by_name($styleNode, 'fontRef');
                if ($fontRef) {
                    $styleFontColor = pptx_resolve_color($fontRef, $themeColors);
                }
            }

            // Text body
            $paragraphs = [];
            $vAlign = $phMeta['valign'] ?? 'top';
            $padTop = 5; $padRight = 10; $padBottom = 5; $padLeft = 10;
            $flipH = false; $flipV = false;
            if ($spPr) {
                $xfrmEl = pptx_first_child_by_name($spPr, 'xfrm');
                if ($xfrmEl) {
                    $flipH = ($xfrmEl->getAttribute('flipH') === '1');
                    $flipV = ($xfrmEl->getAttribute('flipV') === '1');
                }
            }
            $txBody = pptx_first_child_by_name($node, 'txBody');
            if ($txBody) {
                $bodyPr = pptx_first_child_by_name($txBody, 'bodyPr');
                if ($bodyPr) {
                    if ($bodyPr->getAttribute('anchor')) {
                        $anc = $bodyPr->getAttribute('anchor');
                        if ($anc === 'ctr') $vAlign = 'center';
                        elseif ($anc === 'b') $vAlign = 'bottom';
                        elseif ($anc === 't') $vAlign = 'top';
                    }
                    if ($bodyPr->hasAttribute('lIns')) $padLeft = round(((float)$bodyPr->getAttribute('lIns')) / 9525, 1);
                    if ($bodyPr->hasAttribute('rIns')) $padRight = round(((float)$bodyPr->getAttribute('rIns')) / 9525, 1);
                    if ($bodyPr->hasAttribute('tIns')) $padTop = round(((float)$bodyPr->getAttribute('tIns')) / 9525, 1);
                    if ($bodyPr->hasAttribute('bIns')) $padBottom = round(((float)$bodyPr->getAttribute('bIns')) / 9525, 1);
                }

                $lstStyle = pptx_first_child_by_name($txBody, 'lstStyle');
                $lvl1PPr = $lstStyle ? pptx_first_child_by_name($lstStyle, 'lvl1pPr') : null;
                $lvl1DefRPr = $lvl1PPr ? pptx_first_child_by_name($lvl1PPr, 'defRPr') : null;
                $defaultSz = ($lvl1DefRPr && $lvl1DefRPr->getAttribute('sz'))
                    ? ((int)$lvl1DefRPr->getAttribute('sz')) / 100.0
                    : ($phMeta['sz'] ?? 0);
                $defaultAlign = $phMeta['align'] ?? 'l';
                $defaultBold = $phMeta['bold'] ?? false;
                $defaultColor = $styleFontColor ?: ($phMeta['color'] ?? $themeColors['dk1']);

                foreach ($txBody->childNodes as $pNode) {
                    if ($pNode->nodeType !== XML_ELEMENT_NODE || $pNode->localName !== 'p') continue;
                    $pPr = pptx_first_child_by_name($pNode, 'pPr');
                    $algn = ($pPr && $pPr->getAttribute('algn')) ? $pPr->getAttribute('algn') : $defaultAlign;
                    $lvl = ($pPr && $pPr->hasAttribute('lvl')) ? (int)$pPr->getAttribute('lvl') : 0;
                    $marLPx = ($pPr && $pPr->hasAttribute('marL')) ? round(((float)$pPr->getAttribute('marL')) / 9525, 1) : 0;
                    $indentPx = ($pPr && $pPr->hasAttribute('indent')) ? round(((float)$pPr->getAttribute('indent')) / 9525, 1) : 0;

                    $spcAftPt = 0;
                    $spcBefPt = 0;
                    if ($pPr) {
                        $spcAftNode = pptx_first_child_by_name($pPr, 'spcAft');
                        if ($spcAftNode) {
                            $pts = pptx_first_child_by_name($spcAftNode, 'spcPts');
                            if ($pts) $spcAftPt = ((float)$pts->getAttribute('val')) / 100.0;
                        }
                        $spcBefNode = pptx_first_child_by_name($pPr, 'spcBef');
                        if ($spcBefNode) {
                            $pts = pptx_first_child_by_name($spcBefNode, 'spcPts');
                            if ($pts) $spcBefPt = ((float)$pts->getAttribute('val')) / 100.0;
                        }
                    }

                    $buCharNode = $pPr ? pptx_first_child_by_name($pPr, 'buChar') : null;
                    $buAutoNode = $pPr ? pptx_first_child_by_name($pPr, 'buAutoNum') : null;
                    $buNoneNode = $pPr ? pptx_first_child_by_name($pPr, 'buNone') : null;
                    $hasBullet = ($buCharNode || $buAutoNode) && !$buNoneNode;
                    $bulletChar = $buCharNode ? ($buCharNode->getAttribute('char') ?: '•') : ($buAutoNode ? '•' : '');

                    $runs = [];
                    foreach ($pNode->childNodes as $rNode) {
                        if ($rNode->nodeType !== XML_ELEMENT_NODE) continue;
                        if ($rNode->localName === 'r' || $rNode->localName === 'fld') {
                            $tNode = pptx_first_child_by_name($rNode, 't');
                            if (!$tNode) continue;
                            $txt = $tNode->textContent;
                            if ($txt === '') continue;
                            $rPr = pptx_first_child_by_name($rNode, 'rPr');
                            $sz = ($rPr && $rPr->getAttribute('sz')) ? ((int)$rPr->getAttribute('sz')) / 100.0 : ($defaultSz > 0 ? $defaultSz : 14);
                            $bold = ($rPr && $rPr->hasAttribute('b')) ? ($rPr->getAttribute('b') === '1') : $defaultBold;
                            $italic = $rPr ? ($rPr->getAttribute('i') === '1') : false;
                            $rSolid = $rPr ? pptx_first_child_by_name($rPr, 'solidFill') : null;
                            $rColor = $rSolid ? pptx_resolve_color($rSolid, $themeColors) : $defaultColor;
                            $runs[] = [
                                'text' => $txt,
                                'sz' => $sz,
                                'bold' => $bold,
                                'italic' => $italic,
                                'color' => $rColor
                            ];
                        } elseif ($rNode->localName === 'br') {
                            $runs[] = ['text' => "\n", 'sz' => 14, 'bold' => false, 'italic' => false, 'color' => $defaultColor];
                        }
                    }

                    if (!empty($runs)) {
                        $paragraphs[] = [
                            'align' => $algn,
                            'lvl' => $lvl,
                            'marL' => $marLPx,
                            'indent' => $indentPx,
                            'spcAft' => $spcAftPt,
                            'spcBef' => $spcBefPt,
                            'bullet' => $hasBullet,
                            'buChar' => $bulletChar,
                            'runs' => $runs
                        ];
                    }
                }
            }

            if ($fill !== null || $borderColor !== null || !empty($paragraphs)) {
                $elements[] = [
                    'kind' => $isLine ? 'line' : 'shape',
                    'shape' => $shapeType,
                    'x' => $box['x'], 'y' => $box['y'], 'w' => $box['w'], 'h' => $box['h'],
                    'fill' => $fill,
                    'border_color' => $borderColor,
                    'border_width' => $borderWidth,
                    'valign' => $vAlign,
                    'pad' => [$padTop, $padRight, $padBottom, $padLeft],
                    'flipH' => $flipH,
                    'flipV' => $flipV,
                    'paragraphs' => $paragraphs
                ];
            }
        }
    }
    return $elements;
}

function build_pptx_visual_preview(string $realPath, string $origName): ?array {
    if (!class_exists('ZipArchive')) return null;
    $zip = new ZipArchive();
    if ($zip->open($realPath) !== true) return null;

    $themeColors = pptx_parse_theme_colors($zip);
    $presRels = pptx_load_rels($zip, 'ppt/presentation.xml');

    $slideCx = 12192000.0;
    $slideCy = 6858000.0;
    $orderedSlidePaths = [];

    $presXml = $zip->getFromName('ppt/presentation.xml');
    if ($presXml !== false) {
        $presDoc = new DOMDocument();
        if (@$presDoc->loadXML($presXml)) {
            $nsP = 'http://schemas.openxmlformats.org/presentationml/2006/main';
            $nsR = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            $sldSz = $presDoc->getElementsByTagNameNS($nsP, 'sldSz');
            if ($sldSz->length > 0) {
                $cx = (float)$sldSz->item(0)->getAttribute('cx');
                $cy = (float)$sldSz->item(0)->getAttribute('cy');
                if ($cx > 0 && $cy > 0) {
                    $slideCx = $cx;
                    $slideCy = $cy;
                }
            }
            foreach ($presDoc->getElementsByTagNameNS($nsP, 'sldId') as $sldId) {
                $rId = $sldId->getAttributeNS($nsR, 'id') ?: $sldId->getAttribute('r:id');
                if ($rId && isset($presRels[$rId])) {
                    $orderedSlidePaths[] = $presRels[$rId]['target'];
                }
            }
        }
    }

    if (empty($orderedSlidePaths)) {
        $fallback = [];
        for ($idx = 0; $idx < $zip->numFiles; $idx++) {
            $name = $zip->getNameIndex($idx);
            if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $m)) {
                $fallback[(int)$m[1]] = $name;
            }
        }
        ksort($fallback, SORT_NUMERIC);
        $orderedSlidePaths = array_values($fallback);
    }

    $mediaMap = [];
    $layoutCache = [];
    $slides = [];

    foreach ($orderedSlidePaths as $idx => $slidePath) {
        $slideXml = $zip->getFromName($slidePath);
        if ($slideXml === false) continue;
        $slideDoc = new DOMDocument();
        if (!@$slideDoc->loadXML($slideXml)) continue;

        $slideRels = pptx_load_rels($zip, $slidePath);
        $bgColor = pptx_extract_bg($slideDoc, $themeColors);
        $elements = [];
        $phMap = [];

        $layoutPath = null;
        foreach ($slideRels as $relInfo) {
            if (str_contains($relInfo['type'], 'slideLayout')) {
                $layoutPath = $relInfo['target'];
                break;
            }
        }

        if ($layoutPath) {
            if (!isset($layoutCache[$layoutPath])) {
                $lElements = [];
                $lBg = null;
                $lPhMap = [];
                $layoutXml = $zip->getFromName($layoutPath);
                if ($layoutXml !== false) {
                    $lDoc = new DOMDocument();
                    if (@$lDoc->loadXML($layoutXml)) {
                        $lBg = pptx_extract_bg($lDoc, $themeColors);
                        $lRels = pptx_load_rels($zip, $layoutPath);
                        $nsP = 'http://schemas.openxmlformats.org/presentationml/2006/main';
                        $spTrees = $lDoc->getElementsByTagNameNS($nsP, 'spTree');
                        if ($spTrees->length > 0) {
                            $lPhMap = pptx_extract_placeholders($spTrees->item(0), $themeColors, $slideCx, $slideCy);
                            $lElements = pptx_collect_nodes($spTrees->item(0), $lRels, $themeColors, $slideCx, $slideCy, $zip, $mediaMap, true);
                        }
                    }
                }
                $layoutCache[$layoutPath] = ['bg' => $lBg, 'elements' => $lElements, 'phMap' => $lPhMap];
            }
            if ($bgColor === null && $layoutCache[$layoutPath]['bg'] !== null) {
                $bgColor = $layoutCache[$layoutPath]['bg'];
            }
            $phMap = $layoutCache[$layoutPath]['phMap'];
            foreach ($layoutCache[$layoutPath]['elements'] as $le) {
                $elements[] = $le;
            }
        }

        if ($bgColor === null) {
            $bgColor = $themeColors['lt1'] ?? '#FFFFFF';
        }

        $nsP = 'http://schemas.openxmlformats.org/presentationml/2006/main';
        $spTrees = $slideDoc->getElementsByTagNameNS($nsP, 'spTree');
        if ($spTrees->length > 0) {
            $sElements = pptx_collect_nodes($spTrees->item(0), $slideRels, $themeColors, $slideCx, $slideCy, $zip, $mediaMap, false, $phMap);
            foreach ($sElements as $se) {
                $elements[] = $se;
            }
        }

        $plainTitle = 'Slide ' . ($idx + 1);
        foreach ($elements as $el) {
            if (($el['kind'] ?? '') === 'shape' && !empty($el['paragraphs'])) {
                $t = '';
                foreach ($el['paragraphs'][0]['runs'] as $r) $t .= $r['text'];
                $t = trim($t);
                if ($t !== '') {
                    $plainTitle = $t;
                    break;
                }
            }
        }

        $slides[] = [
            'number' => $idx + 1,
            'title' => $plainTitle,
            'bg' => $bgColor,
            'elements' => $elements
        ];
    }

    $zip->close();

    return [
        'preview_type' => 'visual_slides',
        'filename' => $origName,
        'aspect_ratio' => round($slideCx / $slideCy, 4),
        'slide_count' => count($slides),
        'media' => $mediaMap,
        'slides' => $slides
    ];
}
