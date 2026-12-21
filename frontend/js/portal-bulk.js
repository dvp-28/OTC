    // Direct Global Bindings for Bulk User Upload (Guaranteed Zero-Cache Execution)
    window.selectedBulkUserFile = window.selectedBulkUserFile || null;

    function formatBulkFileSize(bytes) {
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' MB';
        if (bytes >= 1024) return (bytes / 1024).toFixed(0) + ' KB';
        return bytes + ' B';
    }

    window.openBulkUserModal = function() {
        // Close Add User form if open
        const userModal = document.getElementById('modal-user-form');
        if (userModal) userModal.classList.remove('visible');

        resetBulkFileInput();
        const modal = document.getElementById('modal-bulk-user-upload');
        if (modal) modal.classList.add('visible');
        if (typeof updateBodyScrollState === 'function') updateBodyScrollState();
    };

    window.resetBulkFileInput = function() {
        selectedBulkUserFile = null;
        window.selectedBulkFileHasDuplicateUsernames = false;
        window.selectedBulkFileDuplicateUsernamesList = [];
        window.selectedBulkFileHasDuplicateNames = false;
        window.selectedBulkFileDuplicateNamesList = [];
        window.selectedBulkFileHasSameFirstLastName = false;
        window.selectedBulkFileSameFirstLastNameList = [];
        window.selectedBulkFileHasDuplicateEmails = false;
        window.selectedBulkFileDuplicateEmailsList = [];
        window.selectedBulkFileHasDuplicateMobiles = false;
        window.selectedBulkFileDuplicateMobilesList = [];
        const fileInput = document.getElementById('bulk-user-file-input');
        if (fileInput) fileInput.value = '';

        const prompt = document.getElementById('bulk-upload-prompt');
        const info = document.getElementById('bulk-file-info');
        const preview = document.getElementById('bulk-preview-container');
        const status = document.getElementById('bulk-upload-status');
        const submitBtn = document.getElementById('btn-submit-bulk-upload');
        const cancelBtn = document.getElementById('btn-cancel-bulk-upload');
        if (cancelBtn) cancelBtn.textContent = 'Cancel';

        if (prompt) prompt.style.display = 'block';
        if (info) info.style.display = 'none';
        if (preview) preview.style.display = 'none';
        const pagEl = document.getElementById('bulk-preview-pagination');
        if (pagEl) {
            pagEl.style.display = 'none';
            pagEl.innerHTML = '';
        }
        window.bulkPreviewPaginationState = { rows: [], page: 1, pageSize: 20 };
        if (status) {
            status.style.display = 'none';
            status.innerHTML = '';
        }
        if (submitBtn) {
            submitBtn.style.display = 'none';
            submitBtn.disabled = true;
            submitBtn.style.opacity = '0.5';
            submitBtn.style.cursor = 'not-allowed';
            submitBtn.dataset.state = 'import';
            submitBtn.innerHTML = `
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
                <span>Import Users</span>
            `;
        }
    };

    window.bulkPreviewPaginationState = { rows: [], page: 1, pageSize: 20 };

    window.syncBulkSubmitButtonState = function(hasErrors) {
        const submitBtn = document.getElementById('btn-submit-bulk-upload');
        if (!submitBtn) return;
        submitBtn.style.display = 'inline-flex';
        submitBtn.disabled = !!hasErrors;
        if (hasErrors) {
            submitBtn.setAttribute('disabled', 'disabled');
            submitBtn.style.opacity = '0.5';
            submitBtn.style.cursor = 'not-allowed';
        } else {
            submitBtn.removeAttribute('disabled');
            submitBtn.style.opacity = '1';
            submitBtn.style.cursor = 'pointer';
        }
    };

    window.renderBulkPreviewPage = function(page) {
        const state = window.bulkPreviewPaginationState || { rows: [], page: 1, pageSize: 20 };
        const tbody = document.getElementById('bulk-preview-tbody');
        const countLabel = document.getElementById('bulk-preview-count-label');
        const pagEl = document.getElementById('bulk-preview-pagination');
        if (!tbody) return;

        const total = state.rows.length;
        const pageSize = state.pageSize || 20;
        const totalPages = Math.max(1, Math.ceil(total / pageSize));
        const currentPage = Math.min(Math.max(1, parseInt(page, 10) || 1), totalPages);
        state.page = currentPage;

        const startIdx = (currentPage - 1) * pageSize;
        const endIdx = Math.min(startIdx + pageSize, total);
        tbody.innerHTML = state.rows.slice(startIdx, endIdx).join('');

        if (countLabel) {
            countLabel.textContent = total > 0
                ? `Showing ${startIdx + 1}-${endIdx} of ${total} records`
                : 'Preview records:';
        }

        if (!pagEl) return;
        if (total <= pageSize) {
            pagEl.style.display = 'none';
            pagEl.innerHTML = '';
            return;
        }

        let btns = '';
        btns += `<button type="button" class="pagination-btn" ${currentPage <= 1 ? 'disabled' : ''} onclick="renderBulkPreviewPage(${currentPage - 1})">&laquo; Prev</button>`;
        const pages = [];
        for (let i = 1; i <= totalPages; i++) {
            if (i === 1 || i === totalPages || (i >= currentPage - 1 && i <= currentPage + 1)) {
                pages.push(i);
            } else if (pages[pages.length - 1] !== '...') {
                pages.push('...');
            }
        }
        pages.forEach(p => {
            if (p === '...') {
                btns += `<span style="padding: 0 0.25rem; color: var(--text-dim);">...</span>`;
            } else {
                btns += `<button type="button" class="pagination-btn ${p === currentPage ? 'active' : ''}" onclick="renderBulkPreviewPage(${p})">${p}</button>`;
            }
        });
        btns += `<button type="button" class="pagination-btn" ${currentPage >= totalPages ? 'disabled' : ''} onclick="renderBulkPreviewPage(${currentPage + 1})">Next &raquo;</button>`;

        pagEl.innerHTML = `
            <span>Page ${currentPage} of ${totalPages} (${total} records)</span>
            <div class="pagination-controls">${btns}</div>
        `;
        pagEl.style.display = 'flex';
    };

    window.setBulkPreviewRows = function(rowHtmls) {
        window.bulkPreviewPaginationState = {
            rows: Array.isArray(rowHtmls) ? rowHtmls : [],
            page: 1,
            pageSize: 20
        };
        window.renderBulkPreviewPage(1);
    };

    window.downloadSampleUserTemplate = function() {
        const a = document.createElement('a');
        a.href = '/api/users/template?format=xlsx&_=' + Date.now();
        a.download = 'ekalavya_officers_bulk_upload_template.xlsx';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        if (typeof showToast === 'function') {
            showToast('Sample template downloaded with Joining Date & Academic Year dropdown', 'success');
        }
    };

    window.downloadSampleUserXlsx = function() {
        window.downloadSampleUserTemplate();
    };

    window.downloadSampleUserCsv = function() {
        const csvContent = "username,password,firstname,lastname,dob,joining_date,academic_year,email,mobile,status,role\n" +
            "AMC010,,Firstname,Lastname,15-03-1990,15-01-2026,2025-2026,officer1@example.invalid,9000000001,Yes,student\n" +
            "AMC011,,Firstname,Lastname,22-07-1992,15-01-2026,2025-2026,officer2@example.invalid,9000000002,Yes,courseadmin\n";

        const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = "ekalavya_users_template.csv";
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        if (typeof showToast === 'function') showToast('Sample user template (.csv) downloaded', 'success');
    };

    window.handleBulkFileSelect = function(event) {
        const file = event.target.files && event.target.files[0];
        if (!file) return;

        const ext = file.name.split('.').pop().toLowerCase();
        if (!['csv', 'xlsx', 'xls', 'tsv', 'txt'].includes(ext)) {
            if (typeof showToast === 'function') showToast('Please upload a valid .csv, .xlsx, or .tsv spreadsheet', 'error');
            resetBulkFileInput();
            return;
        }

        if (file.size > 15 * 1024 * 1024) {
            if (typeof showToast === 'function') showToast('File size exceeds 15MB limit', 'error');
            resetBulkFileInput();
            return;
        }

        selectedBulkUserFile = file;
        window.selectedBulkFileHasDuplicateUsernames = false;
        window.selectedBulkFileDuplicateUsernamesList = [];
        window.selectedBulkFileHasDuplicateNames = false;
        window.selectedBulkFileDuplicateNamesList = [];
        window.selectedBulkFileHasSameFirstLastName = false;
        window.selectedBulkFileSameFirstLastNameList = [];
        window.selectedBulkFileHasDuplicateEmails = false;
        window.selectedBulkFileDuplicateEmailsList = [];
        window.selectedBulkFileHasDuplicateMobiles = false;
        window.selectedBulkFileDuplicateMobilesList = [];

        const prompt = document.getElementById('bulk-upload-prompt');
        const info = document.getElementById('bulk-file-info');
        const nameDisplay = document.getElementById('bulk-file-name-display');
        const submitBtn = document.getElementById('btn-submit-bulk-upload');

        if (prompt) prompt.style.display = 'none';
        if (info) info.style.display = 'flex';
        if (nameDisplay) {
            nameDisplay.textContent = `${file.name} (${formatBulkFileSize(file.size)})`;
        }
        if (submitBtn) {
            submitBtn.style.display = 'inline-flex';
            submitBtn.disabled = false;
            submitBtn.dataset.state = 'import';
            submitBtn.innerHTML = `
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
                <span>Import Users</span>
            `;
        }

        fetchSpreadsheetPreview(file, ext);
    };

    window.fetchExcelPreview = function(file, ext) {
        fetchSpreadsheetPreview(file, ext);
    };

    async function fetchSpreadsheetPreview(file, ext) {
        const preview = document.getElementById('bulk-preview-container');
        const summary = document.getElementById('bulk-preview-summary');
        const thead = document.getElementById('bulk-preview-thead');
        const tbody = document.getElementById('bulk-preview-tbody');
        if (!preview || !summary || !thead || !tbody) return;

        summary.innerHTML = `<span style="color: var(--text-muted);">Reading and validating spreadsheet (.${ext.toUpperCase()})...</span>`;
        thead.innerHTML = `<tr><th style="padding: 0.5rem 0.75rem;">Status</th><th style="padding: 0.5rem 0.75rem;">File Details</th></tr>`;
        tbody.innerHTML = `<tr><td style="padding: 0.6rem 0.75rem; color: #93c5fd;">Parsing spreadsheet...</td><td style="padding: 0.6rem 0.75rem;">Scanning rows, validating accounts, and checking for duplicate mobile numbers...</td></tr>`;
        preview.style.display = 'block';

        const safeEsc = typeof esc === 'function' ? esc : function(s) {
            const d = document.createElement('div');
            d.textContent = s;
            return d.innerHTML;
        };

        try {
            const formData = new FormData();
            formData.append('file', file);
            const token = (typeof csrfToken !== 'undefined' && csrfToken) ? csrfToken : (sessionStorage.getItem('ek_csrf_token') || '');
            if (token) formData.append('csrf_token', token);
            const headers = {};
            if (token) headers['X-CSRF-Token'] = token;

            const res = await fetch('/api/users/bulk-preview', {
                method: 'POST',
                headers: headers,
                body: formData
            });

            if (!res.ok) {
                const errBody = await res.json().catch(() => ({}));
                throw new Error(errBody.message || ('Preview service returned HTTP ' + res.status));
            }

            const json = await res.json();
            if (json.status !== 'success' || !json.data) {
                throw new Error(json.message || 'Invalid spreadsheet data');
            }

            const pData = json.data;
            const rawHeaders = Array.isArray(pData.headers) ? pData.headers : Object.values(pData.headers || {});
            const sampleRows = Array.isArray(pData.sample_rows) ? pData.sample_rows : Object.values(pData.sample_rows || {});
            const totalRows = pData.total_rows || sampleRows.length;

            const dupUsernames = new Set(Array.isArray(pData.duplicate_usernames) ? pData.duplicate_usernames.map(u => String(u).toLowerCase()) : Object.values(pData.duplicate_usernames || {}).map(u => String(u).toLowerCase()));
            const dupUserDetails = pData.duplicate_username_details || {};
            const dbDupUsernames = pData.db_duplicate_usernames || {};

            const dupNames = new Set(Array.isArray(pData.duplicate_names) ? pData.duplicate_names.map(n => String(n).toLowerCase()) : Object.values(pData.duplicate_names || {}).map(n => String(n).toLowerCase()));
            const dupNameDetails = pData.duplicate_name_details || {};

            const sameNameRows = pData.same_name_rows || {};

            const dupEmails = new Set(Array.isArray(pData.duplicate_emails) ? pData.duplicate_emails.map(e => String(e).toLowerCase()) : Object.values(pData.duplicate_emails || {}).map(e => String(e).toLowerCase()));
            const dupEmailDetails = pData.duplicate_email_details || {};
            const dbDupEmails = pData.db_duplicate_emails || {};

            const dupMobiles = new Set(Array.isArray(pData.duplicate_mobiles) ? pData.duplicate_mobiles : Object.values(pData.duplicate_mobiles || {}));
            const dupDetails = pData.duplicate_details || {};
            const dbDupMobiles = pData.db_duplicate_mobiles || {};
            const rowValidations = Array.isArray(pData.row_validations) ? pData.row_validations : Object.values(pData.row_validations || {});

            const normHeaders = rawHeaders.map(h => String(h || '').toLowerCase().replace(/[^a-z0-9]/g, ''));
            const userColIdx = normHeaders.findIndex(nh => nh.includes('user') || nh.includes('login') || nh.includes('officer'));
            const firstColIdx = normHeaders.findIndex(nh => nh.includes('first'));
            const lastColIdx = normHeaders.findIndex(nh => nh.includes('last') || nh.includes('rank'));
            const emailColIdx = normHeaders.findIndex(nh => nh.includes('email'));
            const mobileColIdx = normHeaders.findIndex(nh => nh.includes('mobile') || nh.includes('phone') || nh.includes('contact'));

            // Client-side fallback scan across sample rows
            const localUserSeen = {};
            const localNameSeen = {};
            const localEmailSeen = {};

            sampleRows.forEach((rObj, rIdx) => {
                const rCells = Array.isArray(rObj) ? rObj : Object.values(rObj || {});
                if (userColIdx !== -1 && rCells[userColIdx]) {
                    const uVal = String(rCells[userColIdx]).trim();
                    if (uVal.length > 0) {
                        const uk = uVal.toLowerCase();
                        if (!localUserSeen[uk]) {
                            localUserSeen[uk] = { username: uVal, rows: [rIdx + 1] };
                        } else {
                            localUserSeen[uk].rows.push(rIdx + 1);
                            dupUsernames.add(uk);
                            if (!dupUserDetails[uk]) dupUserDetails[uk] = localUserSeen[uk];
                            else dupUserDetails[uk].rows = Array.from(new Set([...(dupUserDetails[uk].rows || []), ...localUserSeen[uk].rows]));
                        }
                    }
                }

                const fVal = (firstColIdx !== -1 && rCells[firstColIdx]) ? String(rCells[firstColIdx]).trim() : '';
                const lVal = (lastColIdx !== -1 && rCells[lastColIdx]) ? String(rCells[lastColIdx]).trim() : '';
                if (fVal && lVal && fVal.toLowerCase() === lVal.toLowerCase()) {
                    sameNameRows[rIdx + 1] = { row: rIdx + 1, firstname: fVal, lastname: lVal };
                }
                if (fVal && lVal) {
                    const fullN = fVal + ' ' + lVal;
                    const nk = fullN.toLowerCase();
                    if (!localNameSeen[nk]) {
                        localNameSeen[nk] = { name: fullN, rows: [rIdx + 1] };
                    } else {
                        localNameSeen[nk].rows.push(rIdx + 1);
                        dupNames.add(nk);
                        if (!dupNameDetails[nk]) dupNameDetails[nk] = localNameSeen[nk];
                        else dupNameDetails[nk].rows = Array.from(new Set([...(dupNameDetails[nk].rows || []), ...localNameSeen[nk].rows]));
                    }
                }

                if (emailColIdx !== -1 && rCells[emailColIdx]) {
                    const eVal = String(rCells[emailColIdx]).trim();
                    if (eVal.length > 0) {
                        const ek = eVal.toLowerCase();
                        if (!localEmailSeen[ek]) {
                            localEmailSeen[ek] = { email: eVal, rows: [rIdx + 1] };
                        } else {
                            localEmailSeen[ek].rows.push(rIdx + 1);
                            dupEmails.add(ek);
                            if (!dupEmailDetails[ek]) dupEmailDetails[ek] = localEmailSeen[ek];
                            else dupEmailDetails[ek].rows = Array.from(new Set([...(dupEmailDetails[ek].rows || []), ...localEmailSeen[ek].rows]));
                        }
                    }
                }
            });

            const hasFileDupUsernames = (dupUsernames.size > 0);
            const hasDbDupUsernames = (Object.keys(dbDupUsernames).length > 0);
            window.selectedBulkFileHasDuplicateUsernames = (hasFileDupUsernames || hasDbDupUsernames);
            const fileDupUsersList = Array.from(dupUsernames).map(uk => (dupUserDetails[uk] && dupUserDetails[uk].username) ? dupUserDetails[uk].username : uk);
            const dbDupUsersList = Object.entries(dbDupUsernames).map(([uk, uname]) => `${uname || uk} (already registered in system)`);
            window.selectedBulkFileDuplicateUsernamesList = [...fileDupUsersList, ...dbDupUsersList];

            const hasSameNames = (Object.keys(sameNameRows).length > 0);
            window.selectedBulkFileHasSameFirstLastName = hasSameNames;
            window.selectedBulkFileSameFirstLastNameList = Object.values(sameNameRows).map(sn => `${sn.firstname} (Row ${sn.row})`);

            window.selectedBulkFileHasDuplicateNames = (dupNames.size > 0);
            window.selectedBulkFileDuplicateNamesList = Array.from(dupNames).map(nk => (dupNameDetails[nk] && dupNameDetails[nk].name) ? dupNameDetails[nk].name : nk);

            const hasFileDupEmails = (dupEmails.size > 0);
            const hasDbDupEmails = (Object.keys(dbDupEmails).length > 0);
            window.selectedBulkFileHasDuplicateEmails = (hasFileDupEmails || hasDbDupEmails);
            const fileDupEmailsList = Array.from(dupEmails).map(ek => (dupEmailDetails[ek] && dupEmailDetails[ek].email) ? dupEmailDetails[ek].email : ek);
            const dbDupEmailsList = Object.entries(dbDupEmails).map(([ek, uname]) => `${ek} (already registered to ${uname})`);
            window.selectedBulkFileDuplicateEmailsList = [...fileDupEmailsList, ...dbDupEmailsList];

            const hasFileDupMobiles = (dupMobiles.size > 0);
            const hasDbDupMobiles = (Object.keys(dbDupMobiles).length > 0);
            window.selectedBulkFileHasDuplicateMobiles = (hasFileDupMobiles || hasDbDupMobiles);
            const fileDupList = Array.from(dupMobiles).map(n10 => (dupDetails[n10] && dupDetails[n10].mobile) ? dupDetails[n10].mobile : n10);
            const dbDupList = Object.entries(dbDupMobiles).map(([n10, uname]) => `${n10} (already registered to ${uname})`);
            window.selectedBulkFileDuplicateMobilesList = [...fileDupList, ...dbDupList];

            // Render header
            let headerHtml = '<tr>';
            rawHeaders.forEach(h => {
                headerHtml += `<th>${safeEsc(h)}</th>`;
            });
            headerHtml += '</tr>';
            thead.innerHTML = headerHtml;

            // Render all parsed rows with pagination
            const rowHtmls = [];
            let totalInvalidCells = 0;
            const warningReasons = new Set();

            sampleRows.forEach((rowObj, rIdx) => {
                let rowHtml = '<tr>';
                const cells = Array.isArray(rowObj) ? rowObj : Object.values(rowObj || {});
                const rowValInfo = rowValidations[rIdx] || null;
                let rowIsSuspended = false;
                let rowIsInstAdmin = false;
                normHeaders.forEach((nh, hIdx) => {
                    if (nh.includes('status') || nh.includes('suspend') || nh.includes('active')) {
                        const sv = String(cells[hIdx] || '').trim().toLowerCase();
                        if (['no', 'n', 'suspended', 'inactive', 'deactive', '1', 'permanently suspended'].includes(sv)) {
                            rowIsSuspended = true;
                        }
                    }
                    if (nh.includes('role') || nh.includes('perm')) {
                        const rChk = validateRoleValue(cells[hIdx]);
                        if (rChk.isValid && rChk.normalized === 'instituteadmin') {
                            rowIsInstAdmin = true;
                        }
                    }
                });
                const dobColIdx = normHeaders.findIndex(nh => nh === 'dob' || nh.includes('dateofbirth') || nh.includes('birthdate') || nh.includes('birthday'));
                const rowFirstName = (firstColIdx !== -1 && cells[firstColIdx]) ? String(cells[firstColIdx]).trim() : '';
                const rowDobVal = (dobColIdx !== -1 && cells[dobColIdx]) ? String(cells[dobColIdx]).trim() : '';

                cells.forEach((val, idx) => {
                    const colKey = normHeaders[idx] || '';
                    let isValid = true;
                    let errMsg = '';
                    let displayVal = val;

                    // VAPT #1: a blank password is generated randomly by the server on upload
                    const isEmptyCell = (val === null || val === undefined || String(val).trim().length === 0);
                    const isAutoPwd = colKey.includes('pass') && isEmptyCell;
                    const isOptionalCol = (
                        isAutoPwd ||
                        colKey.includes('course') ||
                        colKey === 'dob' || colKey.includes('dateofbirth') || colKey.includes('birthdate') || colKey.includes('birthday') ||
                        colKey === 'doj' || colKey.includes('joining') || colKey.includes('joindate') ||
                        colKey.includes('academicyear') || colKey.includes('acadyear')
                    );

                    if (isEmptyCell && isOptionalCol) {
                        isValid = true;
                        displayVal = isAutoPwd ? 'Auto-generated on upload' : '';
                    } else if (isEmptyCell) {
                        isValid = false;
                        errMsg = 'Required field missing: this field cannot be blank';
                    } else if (colKey.includes('user')) {
                        const sVal = String(val).trim();
                        if (sVal.length < 3 || sVal.length > 50 || !/^[a-zA-Z0-9._-]+$/.test(sVal)) {
                            isValid = false;
                            errMsg = 'Username must be 3-50 alphanumeric characters (dot, underscore, hyphen permitted)';
                        } else if (dupUsernames.has(sVal.toLowerCase())) {
                            isValid = false;
                            const uInfo = dupUserDetails[sVal.toLowerCase()];
                            const rowsInfo = (uInfo && uInfo.rows && uInfo.rows.length > 0) ? ` (e.g. Rows ${uInfo.rows.join(', ')})` : '';
                            errMsg = `Duplicate username detected: Identical username (${sVal}) is entered for multiple users in this file${rowsInfo}. Duplicate usernames are not allowed.`;
                        } else if (dbDupUsernames[sVal.toLowerCase()]) {
                            isValid = false;
                            errMsg = `Username already registered in database: Username (${sVal}) is already present in the system. Duplicate usernames are not allowed.`;
                        }
                    } else if (colKey.includes('pass')) {
                        const pwdChk = validatePasswordSecurityPolicy(val);
                        if (!pwdChk.isValid) {
                            isValid = false;
                            errMsg = 'Password must be at least 8 characters with uppercase, lowercase, number, and special symbol (e.g. Kq7#mPz2)';
                        }
                    } else if (colKey === 'dob' || colKey.includes('dateofbirth') || colKey.includes('birthdate') || colKey.includes('birthday')) {
                        if (rowValInfo && rowValInfo.errors && rowValInfo.errors.dob) {
                            isValid = false;
                            errMsg = rowValInfo.errors.dob;
                        }
                    } else if (colKey === 'doj' || colKey.includes('joining') || colKey.includes('joindate')) {
                        if (rowValInfo && rowValInfo.errors && rowValInfo.errors.doj) {
                            isValid = false;
                            errMsg = rowValInfo.errors.doj;
                        }
                    } else if (colKey.includes('first')) {
                        const sVal = String(val).trim();
                        if (sVal.length < 2 || sVal.length > 50) {
                            isValid = false;
                            errMsg = 'First Name / Initials must be 2-50 characters';
                        } else {
                            const otherVal = (lastColIdx !== -1 && cells[lastColIdx]) ? String(cells[lastColIdx]).trim() : '';
                            if (otherVal && sVal.toLowerCase() === otherVal.toLowerCase()) {
                                isValid = false;
                                errMsg = `First Name and Last Name cannot contain the same value ('${sVal}').`;
                            } else if (otherVal) {
                                const fullN = sVal + ' ' + otherVal;
                                if (dupNames.has(fullN.toLowerCase())) {
                                    isValid = false;
                                    const nInfo = dupNameDetails[fullN.toLowerCase()];
                                    const rowsInfo = (nInfo && nInfo.rows && nInfo.rows.length > 0) ? ` (Rows ${nInfo.rows.join(', ')})` : '';
                                    errMsg = `Duplicate name detected: Identical First & Last Name (${fullN}) is entered for multiple users in this file${rowsInfo}. Duplicate names are not allowed.`;
                                }
                            }
                        }
                    } else if (colKey.includes('last') || colKey.includes('rank')) {
                        const sVal = String(val).trim();
                        if (sVal.length < 2 || sVal.length > 50) {
                            isValid = false;
                            errMsg = 'Last Name / Rank must be 2-50 characters';
                        } else {
                            const otherVal = (firstColIdx !== -1 && cells[firstColIdx]) ? String(cells[firstColIdx]).trim() : '';
                            if (otherVal && sVal.toLowerCase() === otherVal.toLowerCase()) {
                                isValid = false;
                                errMsg = `First Name and Last Name cannot contain the same value ('${sVal}').`;
                            } else if (otherVal) {
                                const fullN = otherVal + ' ' + sVal;
                                if (dupNames.has(fullN.toLowerCase())) {
                                    isValid = false;
                                    const nInfo = dupNameDetails[fullN.toLowerCase()];
                                    const rowsInfo = (nInfo && nInfo.rows && nInfo.rows.length > 0) ? ` (Rows ${nInfo.rows.join(', ')})` : '';
                                    errMsg = `Duplicate name detected: Identical First & Last Name (${fullN}) is entered for multiple users in this file${rowsInfo}. Duplicate names are not allowed.`;
                                }
                            }
                        }
                    } else if (colKey.includes('email')) {
                        const sVal = String(val).trim();
                        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(sVal)) {
                            isValid = false;
                            errMsg = 'Invalid official email address format (e.g. officer@amc.gov.in)';
                        } else if (dupEmails.has(sVal.toLowerCase())) {
                            isValid = false;
                            const eInfo = dupEmailDetails[sVal.toLowerCase()];
                            const rowsInfo = (eInfo && eInfo.rows && eInfo.rows.length > 0) ? ` (Rows ${eInfo.rows.join(', ')})` : '';
                            errMsg = `Duplicate official email detected: Identical email (${sVal}) is entered for multiple users in this file${rowsInfo}. Each user must have a unique email address.`;
                        } else if (dbDupEmails[sVal.toLowerCase()]) {
                            isValid = false;
                            errMsg = `Official email already registered in database: Identical email (${sVal}) is already registered to user "${dbDupEmails[sVal.toLowerCase()]}". Each user must have a unique email address.`;
                        }
                    } else if (colKey.includes('mobile') || colKey.includes('phone') || colKey.includes('contact')) {
                        const cleanPhone = String(val).replace(/\D/g, '');
                        if (cleanPhone.length < 10 || cleanPhone.length > 15) {
                            isValid = false;
                            errMsg = 'Mobile number must contain at least 10 valid digits';
                        } else {
                            const norm10 = cleanPhone.slice(-10);
                            if (dupMobiles.has(norm10)) {
                                isValid = false;
                                const firstInfo = dupDetails[norm10];
                                errMsg = `Duplicate mobile number detected: Identical number (${val}) is used in multiple rows (e.g. Row ${firstInfo ? firstInfo.row : '?'}). Mobile numbers must be unique across all accounts.`;
                            } else if (dbDupMobiles[norm10]) {
                                isValid = false;
                                errMsg = `Mobile number already registered in database: Identical number (${val}) is already registered to user "${dbDupMobiles[norm10]}". Mobile numbers must be globally unique.`;
                            }
                        }
                    } else if (colKey.includes('status') || colKey.includes('suspend') || colKey.includes('active')) {
                        const s = String(val).toLowerCase();
                        if (!['yes', 'no', 'y', 'n', 'active', 'suspended', 'inactive', 'deactive', 'permanently suspended', '0', '1'].includes(s)) {
                            isValid = false;
                            errMsg = "Active Status must be 'Yes' (Active) or 'No' (Deactive)";
                        }
                    } else if (colKey.includes('role') || colKey.includes('perm')) {
                        const roleChk = validateRoleValue(val);
                        if (!roleChk.isValid) {
                            isValid = false;
                            errMsg = 'Role must be student (Student Officer), courseadmin (Course Admin), or instituteadmin (Institute Admin)';
                        }
                    } else if (colKey.includes('course')) {
                        isValid = true;
                    }

                    // Check backend row validation errors
                    if (rowValInfo && rowValInfo.errors) {
                        if (colKey.includes('user') && rowValInfo.errors.username) {
                            isValid = false;
                            errMsg = rowValInfo.errors.username;
                        }
                        if (colKey.includes('first') && rowValInfo.errors.firstname) {
                            isValid = false;
                            errMsg = rowValInfo.errors.firstname;
                        }
                        if (colKey.includes('last') && rowValInfo.errors.lastname) {
                            isValid = false;
                            errMsg = rowValInfo.errors.lastname;
                        }
                        if (colKey.includes('email') && rowValInfo.errors.email) {
                            isValid = false;
                            errMsg = rowValInfo.errors.email;
                        }
                        if (colKey.includes('mobile') && rowValInfo.errors.mobile) {
                            isValid = false;
                            errMsg = rowValInfo.errors.mobile;
                        }
                        if ((colKey === 'doj' || colKey.includes('joining') || colKey.includes('joindate')) && rowValInfo.errors.doj) {
                            isValid = false;
                            errMsg = rowValInfo.errors.doj;
                        }
                    }

                    if (!isValid) {
                        totalInvalidCells++;
                        if (colKey.includes('pass')) warningReasons.add('Password policy');
                        else if (colKey.includes('role') || colKey.includes('perm')) warningReasons.add('Role / Permissions');
                        else if (colKey.includes('email')) {
                            if (dupEmails.has(String(val).trim().toLowerCase()) || dbDupEmails[String(val).trim().toLowerCase()]) {
                                warningReasons.add('Duplicate/already registered email addresses');
                            } else {
                                warningReasons.add('Email address format');
                            }
                        }
                        else if (colKey.includes('mobile') || colKey.includes('phone') || colKey.includes('contact')) warningReasons.add('Duplicate/already registered mobile numbers');
                        else if (colKey.includes('user')) {
                            if (dupUsernames.has(String(val).trim().toLowerCase()) || dbDupUsernames[String(val).trim().toLowerCase()] || (rowValInfo && rowValInfo.errors && rowValInfo.errors.username)) {
                                warningReasons.add('Duplicate/already registered usernames');
                            } else {
                                warningReasons.add('Username format');
                            }
                        }
                        else if (colKey.includes('first') || colKey.includes('last')) {
                            const otherVal = colKey.includes('first') ? ((lastColIdx !== -1 && cells[lastColIdx]) ? String(cells[lastColIdx]).trim() : '') : ((firstColIdx !== -1 && cells[firstColIdx]) ? String(cells[firstColIdx]).trim() : '');
                            if (otherVal && String(val).trim().toLowerCase() === otherVal.toLowerCase()) {
                                warningReasons.add('Identical First & Last Name in same row');
                            } else {
                                warningReasons.add('Duplicate/invalid name fields');
                            }
                        }
                        else if (colKey.includes('status')) warningReasons.add('Active status');
                        else if (colKey.includes('course')) warningReasons.add('Assigned courses');
                        else warningReasons.add('Required fields');
                    }

                    const cellClass = !isValid
                        ? 'bulk-cell-invalid'
                        : (idx === 0 ? 'bulk-cell-first' : '');

                    const maskVal = (colKey.includes('pass') && displayVal) ? '••••••••' : displayVal;
                    const fallbackEmpty = isOptionalCol ? '' : 'EMPTY *';
                    rowHtml += `<td class="${cellClass}" title="${safeEsc(errMsg || 'Valid')}">${safeEsc(maskVal || fallbackEmpty)}${!isValid ? ' ⚠️' : ''}</td>`;
                });
                rowHtml += '</tr>';
                rowHtmls.push(rowHtml);
            });
            window.setBulkPreviewRows(rowHtmls);

            const hasAnyDups = window.selectedBulkFileHasDuplicateUsernames || window.selectedBulkFileHasSameFirstLastName || window.selectedBulkFileHasDuplicateNames || window.selectedBulkFileHasDuplicateEmails || window.selectedBulkFileHasDuplicateMobiles;
            const hasErrors = (totalInvalidCells > 0 || hasAnyDups || (pData.error_count && pData.error_count > 0));
            window.selectedBulkFileHasErrors = hasErrors;

            if (hasAnyDups) {
                const dupParts = [];
                if (window.selectedBulkFileHasDuplicateUsernames) {
                    dupParts.push(`Duplicate / already registered usernames: [${window.selectedBulkFileDuplicateUsernamesList.join(', ')}]`);
                }
                if (window.selectedBulkFileHasSameFirstLastName) {
                    dupParts.push(`Identical First & Last Name within row: [${window.selectedBulkFileSameFirstLastNameList.join(', ')}]`);
                }
                if (window.selectedBulkFileHasDuplicateNames) {
                    dupParts.push(`Duplicate officer names: [${window.selectedBulkFileDuplicateNamesList.join(', ')}]`);
                }
                if (window.selectedBulkFileHasDuplicateEmails) {
                    dupParts.push(`Duplicate / already registered emails: [${window.selectedBulkFileDuplicateEmailsList.join(', ')}]`);
                }
                if (window.selectedBulkFileHasDuplicateMobiles) {
                    dupParts.push(`Duplicate / already registered mobile numbers: [${window.selectedBulkFileDuplicateMobilesList.join(', ')}]`);
                }
                summary.innerHTML = `<span class="bulk-summary-msg is-error">⚠️ Detected ${totalRows} data row(s). Validation Error: Duplicate values detected: ${safeEsc(dupParts.join('; '))}. Duplicate entries are strictly not allowed.</span>`;
            } else if (hasErrors) {
                const reasonStr = (pData.error_summary && pData.error_summary.length > 0)
                    ? pData.error_summary.slice(0, 3).join(' • ')
                    : Array.from(warningReasons).join(', ');
                summary.innerHTML = `<span class="bulk-summary-msg is-error">⚠️ Detected ${totalRows} data row(s). Validation warnings detected in ${safeEsc(reasonStr || 'highlighted fields')}.</span>`;
            } else {
                summary.innerHTML = `<span class="bulk-summary-msg is-success">✓ Detected ${totalRows} data row(s). All required columns, unique usernames, unique mobile numbers, and dates verified.</span>`;
            }
            window.syncBulkSubmitButtonState(hasErrors);
        } catch (err) {
            console.error('Spreadsheet preview failed:', err);
            // If it's a CSV file and network failed, try client-side CSV preview as fallback
            if (['csv', 'tsv', 'txt'].includes(ext)) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    parseAndRenderCsvPreview(e.target.result, ext === 'tsv' ? '\t' : ',');
                };
                reader.readAsText(file);
                return;
            }

            window.selectedBulkFileHasErrors = true;
            summary.innerHTML = `<span style="color: #fca5a5; font-weight: 700;">⚠️ Validation Error: Could not inspect spreadsheet. ${safeEsc(err.message || 'Error parsing file')}</span>`;
            thead.innerHTML = `<tr><th style="padding: 0.5rem 0.75rem; color: #fca5a5;">Validation Status</th><th style="padding: 0.5rem 0.75rem;">Action Required</th></tr>`;
            tbody.innerHTML = `<tr><td style="padding: 0.6rem 0.75rem; color: #fca5a5; font-weight: 600;">Spreadsheet inspection failed (${safeEsc(file.name)})</td><td style="padding: 0.6rem 0.75rem; color: #fca5a5;">${safeEsc(err.message || 'File could not be parsed')}. Please check the file format or export as CSV and re-upload.</td></tr>`;
            const submitBtn = document.getElementById('btn-submit-bulk-upload');
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.style.opacity = '0.5';
            }
        }
    }

    function validateRoleValue(val) {
        if (!val || (typeof val !== 'string' && typeof val !== 'number')) {
            return { isValid: false, normalized: null };
        }
        const raw = String(val).trim().toLowerCase();
        if (!raw) return { isValid: false, normalized: null };

        // Strip punctuation, whitespace, brackets, hyphens, underscores
        const clean = raw.replace(/[^a-z0-9]/g, '');

        // 1. Institute Admin checks (Institute Admin, instituteadmin, instituteadministrator, superadmin, etc.)
        if (
            clean === 'instituteadmin' ||
            clean === 'instituteadministrator' ||
            clean === 'superadmin' ||
            clean === 'superadministrator' ||
            clean === 'instadmin' ||
            clean.includes('institute') ||
            clean.includes('superadmin')
        ) {
            return { isValid: true, normalized: 'instituteadmin' };
        }

        // 2. Course Admin checks (Course Admin, courseadmin, courseadministrator, course, instructor, faculty, etc.)
        if (
            clean === 'courseadmin' ||
            clean === 'courseadministrator' ||
            clean === 'course' ||
            clean === 'instructor' ||
            clean === 'faculty' ||
            clean === 'teacher' ||
            clean.includes('course') ||
            clean.includes('instructor') ||
            clean.includes('faculty') ||
            clean.includes('teach')
        ) {
            return { isValid: true, normalized: 'courseadmin' };
        }

        // 3. Student / Student Officer checks (Student Officer, student, officer, cadet, trainee)
        if (
            clean === 'student' ||
            clean === 'studentofficer' ||
            clean === 'officer' ||
            clean === 'cadet' ||
            clean === 'trainee' ||
            clean.includes('student') ||
            clean.includes('officer') ||
            clean.includes('cadet') ||
            clean.includes('trainee')
        ) {
            return { isValid: true, normalized: 'student' };
        }

        // 4. Fallback 'admin' or 'administrator' -> courseadmin
        if (clean === 'admin' || clean === 'administrator') {
            return { isValid: true, normalized: 'courseadmin' };
        }

        return { isValid: false, normalized: null };
    }
    window.validateRoleValue = validateRoleValue;

    function validatePasswordSecurityPolicy(pwd) {
        const s = String(pwd || '');
        return {
            length: s.length >= 8,
            upper: /[A-Z]/.test(s),
            lower: /[a-z]/.test(s),
            digit: /[0-9]/.test(s),
            special: /[^a-zA-Z0-9]/.test(s),
            isValid: (s.length >= 8 && /[A-Z]/.test(s) && /[a-z]/.test(s) && /[0-9]/.test(s) && /[^a-zA-Z0-9]/.test(s))
        };
    }
    window.validatePasswordSecurityPolicy = validatePasswordSecurityPolicy;

    function validateUserFormPasswordLive(pwd) {
        const res = validatePasswordSecurityPolicy(pwd);
        const setStatus = (id, valid) => {
            const el = document.getElementById(id);
            if (!el) return;
            const icon = el.querySelector('.pwd-chk-icon');
            if (valid) {
                el.style.color = '#4ade80';
                if (icon) {
                    icon.textContent = '✓';
                    icon.style.fontWeight = '700';
                }
            } else {
                el.style.color = 'var(--text-muted)';
                if (icon) {
                    icon.textContent = '•';
                    icon.style.fontWeight = 'normal';
                }
            }
        };

        setStatus('pwd-chk-len', res.length);
        setStatus('pwd-chk-upper', res.upper);
        setStatus('pwd-chk-lower', res.lower);
        setStatus('pwd-chk-digit', res.digit);
        setStatus('pwd-chk-special', res.special);

        const statusEl = document.getElementById('user-password-policy-status');
        const isCreate = !document.getElementById('user-form-id').value;

        if (statusEl) {
            if (!pwd) {
                if (isCreate) {
                    statusEl.textContent = 'Required';
                    statusEl.style.color = '#f87171';
                } else {
                    statusEl.textContent = 'Unchanged';
                    statusEl.style.color = 'var(--text-muted)';
                }
            } else if (res.isValid) {
                statusEl.textContent = '✓ Valid Password';
                statusEl.style.color = '#4ade80';
            } else {
                statusEl.textContent = 'Requirements Not Met';
                statusEl.style.color = '#f87171';
            }
        }
    }
    window.validateUserFormPasswordLive = validateUserFormPasswordLive;

    function parseAndRenderCsvPreview(text, delimiter) {
        const lines = text.split(/\r?\n/).filter(line => line.trim().length > 0 && !line.trim().startsWith('#') && !line.trim().startsWith('//'));
        if (lines.length === 0) return;

        const preview = document.getElementById('bulk-preview-container');
        const summary = document.getElementById('bulk-preview-summary');
        const thead = document.getElementById('bulk-preview-thead');
        const tbody = document.getElementById('bulk-preview-tbody');
        if (!preview || !summary || !thead || !tbody) return;

        const safeEsc = typeof esc === 'function' ? esc : function(s) {
            const d = document.createElement('div');
            d.textContent = s;
            return d.innerHTML;
        };

        const rawHeaders = lines[0].split(delimiter).map(h => h.trim().replace(/^["']|["']$/g, ''));
        const normHeaders = rawHeaders.map(h => h.toLowerCase().replace(/[^a-z0-9]/g, ''));

        // Identify columns
        let mobileColIdx = -1;
        let userColIdx = -1;
        let firstColIdx = -1;
        let lastColIdx = -1;
        let emailColIdx = -1;
        normHeaders.forEach((nh, idx) => {
            if (mobileColIdx === -1 && (nh.includes('mobile') || nh.includes('phone') || nh.includes('contact'))) {
                mobileColIdx = idx;
            }
            if (userColIdx === -1 && (nh.includes('user') || nh.includes('login') || nh.includes('officer'))) {
                userColIdx = idx;
            }
            if (firstColIdx === -1 && nh.includes('first')) {
                firstColIdx = idx;
            }
            if (lastColIdx === -1 && (nh.includes('last') || nh.includes('rank'))) {
                lastColIdx = idx;
            }
            if (emailColIdx === -1 && nh.includes('email')) {
                emailColIdx = idx;
            }
        });

        // Pre-scan all data rows to detect duplicate usernames, names, emails, and mobile numbers
        const dataLines = lines.slice(1);
        const totalRows = dataLines.length;
        const userMap = {};
        const dupUsernames = new Set();
        const dupUserDetails = {};
        const nameMap = {};
        const dupNames = new Set();
        const dupNameDetails = {};
        const sameNameRows = {};
        const emailMap = {};
        const dupEmails = new Set();
        const dupEmailDetails = {};
        const mobileMap = {};
        const dupMobiles = new Set();
        const dupDetails = {};

        dataLines.forEach((line, rIdx) => {
            const cells = line.split(delimiter).map(c => c.trim().replace(/^["']|["']$/g, ''));
            const uname = userColIdx !== -1 && cells[userColIdx] ? cells[userColIdx].trim() : `Row ${rIdx + 2}`;

            if (userColIdx !== -1 && cells[userColIdx]) {
                const rawU = cells[userColIdx].trim();
                const uKey = rawU.toLowerCase();
                if (uKey.length > 0) {
                    if (!userMap[uKey]) {
                        userMap[uKey] = { username: rawU, row: rIdx + 2, rows: [rIdx + 2] };
                    } else {
                        userMap[uKey].rows.push(rIdx + 2);
                        dupUsernames.add(uKey);
                        dupUserDetails[uKey] = userMap[uKey];
                    }
                }
            }

            const fVal = (firstColIdx !== -1 && cells[firstColIdx]) ? cells[firstColIdx].trim() : '';
            const lVal = (lastColIdx !== -1 && cells[lastColIdx]) ? cells[lastColIdx].trim() : '';
            if (fVal && lVal && fVal.toLowerCase() === lVal.toLowerCase()) {
                sameNameRows[rIdx + 2] = { row: rIdx + 2, firstname: fVal, lastname: lVal, username: uname };
            }
            if (fVal && lVal) {
                const fullN = fVal + ' ' + lVal;
                const nKey = fullN.toLowerCase();
                if (!nameMap[nKey]) {
                    nameMap[nKey] = { name: fullN, row: rIdx + 2, rows: [rIdx + 2], usernames: [uname] };
                } else {
                    nameMap[nKey].rows.push(rIdx + 2);
                    nameMap[nKey].usernames.push(uname);
                    dupNames.add(nKey);
                    dupNameDetails[nKey] = nameMap[nKey];
                }
            }

            if (emailColIdx !== -1 && cells[emailColIdx]) {
                const rawE = cells[emailColIdx].trim();
                const eKey = rawE.toLowerCase();
                if (eKey.length > 0) {
                    if (!emailMap[eKey]) {
                        emailMap[eKey] = { email: rawE, row: rIdx + 2, rows: [rIdx + 2], usernames: [uname] };
                    } else {
                        emailMap[eKey].rows.push(rIdx + 2);
                        emailMap[eKey].usernames.push(uname);
                        dupEmails.add(eKey);
                        dupEmailDetails[eKey] = emailMap[eKey];
                    }
                }
            }

            if (mobileColIdx !== -1 && cells[mobileColIdx]) {
                const rawMob = cells[mobileColIdx].trim();
                const cleanMob = rawMob.replace(/\D/g, '');
                if (cleanMob.length >= 10) {
                    const norm10 = cleanMob.slice(-10);
                    if (!mobileMap[norm10]) {
                        mobileMap[norm10] = { mobile: rawMob, row: rIdx + 2, usernames: [uname] };
                    } else {
                        mobileMap[norm10].usernames.push(uname);
                        dupMobiles.add(norm10);
                        dupDetails[norm10] = mobileMap[norm10];
                    }
                }
            }
        });

        const existingUsers = Array.isArray(window.allUsers) ? window.allUsers : [];
        const dbUsersMap = {};
        const dbEmailsMap = {};
        const dbMobilesMap = {};
        existingUsers.forEach(u => {
            if (u.username) dbUsersMap[u.username.toLowerCase()] = u.username;
            if (u.email) dbEmailsMap[u.email.toLowerCase()] = u.username;
            const m = String(u.mobile || u.phone1 || u.phone2 || '').replace(/\D/g, '');
            if (m.length >= 10) dbMobilesMap[m.slice(-10)] = u.username;
        });

        const fileDupUsersList = Array.from(dupUsernames).map(uKey => (dupUserDetails[uKey] && dupUserDetails[uKey].username) ? dupUserDetails[uKey].username : uKey);
        const dbDupUsersInFile = [];
        Object.keys(userMap).forEach(uk => {
            if (dbUsersMap[uk]) dbDupUsersInFile.push(`${dbUsersMap[uk]} (already registered in system)`);
        });
        window.selectedBulkFileHasDuplicateUsernames = (fileDupUsersList.length > 0 || dbDupUsersInFile.length > 0);
        window.selectedBulkFileDuplicateUsernamesList = [...fileDupUsersList, ...dbDupUsersInFile];

        const hasSameNames = (Object.keys(sameNameRows).length > 0);
        window.selectedBulkFileHasSameFirstLastName = hasSameNames;
        window.selectedBulkFileSameFirstLastNameList = Object.values(sameNameRows).map(sn => `${sn.firstname} (Row ${sn.row})`);

        window.selectedBulkFileHasDuplicateNames = (dupNames.size > 0);
        window.selectedBulkFileDuplicateNamesList = Array.from(dupNames).map(nKey => (dupNameDetails[nKey] && dupNameDetails[nKey].name) ? dupNameDetails[nKey].name : nKey);

        const fileDupEmailsList = Array.from(dupEmails).map(eKey => (dupEmailDetails[eKey] && dupEmailDetails[eKey].email) ? dupEmailDetails[eKey].email : eKey);
        const dbDupEmailsInFile = [];
        Object.keys(emailMap).forEach(ek => {
            if (dbEmailsMap[ek]) dbDupEmailsInFile.push(`${emailMap[ek].email} (already registered to ${dbEmailsMap[ek]})`);
        });
        window.selectedBulkFileHasDuplicateEmails = (fileDupEmailsList.length > 0 || dbDupEmailsInFile.length > 0);
        window.selectedBulkFileDuplicateEmailsList = [...fileDupEmailsList, ...dbDupEmailsInFile];

        const fileDupMobilesList = Array.from(dupMobiles).map(n10 => (dupDetails[n10] && dupDetails[n10].mobile) ? dupDetails[n10].mobile : n10);
        const dbDupMobilesInFile = [];
        Object.keys(mobileMap).forEach(m10 => {
            if (dbMobilesMap[m10]) dbDupMobilesInFile.push(`${mobileMap[m10].mobile} (already registered to ${dbMobilesMap[m10]})`);
        });
        window.selectedBulkFileHasDuplicateMobiles = (fileDupMobilesList.length > 0 || dbDupMobilesInFile.length > 0);
        window.selectedBulkFileDuplicateMobilesList = [...fileDupMobilesList, ...dbDupMobilesInFile];

        let headerHtml = '<tr>';
        rawHeaders.forEach(h => {
            headerHtml += `<th style="padding: 0.45rem 0.6rem; border-bottom: 1px solid var(--border-subtle);">${safeEsc(h)}</th>`;
        });
        headerHtml += '</tr>';
        thead.innerHTML = headerHtml;

        let totalInvalidCells = 0;
        const warningReasons = new Set();
        const rowHtmls = [];
        const sampleRows = lines.slice(1);

        sampleRows.forEach(line => {
            const cells = line.split(delimiter).map(c => c.trim().replace(/^["']|["']$/g, ''));
            let rowIsSuspendedCsv = false;
            let rowIsInstAdminCsv = false;
            rawHeaders.forEach((h, hIdx) => {
                const hk = h.toLowerCase();
                if (hk.includes('status') || hk.includes('suspend') || hk.includes('active')) {
                    const sv = (cells[hIdx] || '').toString().trim().toLowerCase();
                    if (['no', 'n', 'suspended', 'inactive', 'deactive', '1', 'permanently suspended'].includes(sv)) {
                        rowIsSuspendedCsv = true;
                    }
                }
                if (hk.includes('role') || hk.includes('perm')) {
                    const rChk = validateRoleValue(cells[hIdx]);
                    if (rChk.isValid && rChk.normalized === 'instituteadmin') {
                        rowIsInstAdminCsv = true;
                    }
                }
            });
            const dobCsvIdx = normHeaders.findIndex(nh => nh === 'dob' || nh.includes('dateofbirth') || nh.includes('birthdate') || nh.includes('birthday'));
            const csvFirst = (firstColIdx !== -1 && cells[firstColIdx]) ? cells[firstColIdx].trim() : '';
            const csvDob = (dobCsvIdx !== -1 && cells[dobCsvIdx]) ? cells[dobCsvIdx].trim() : '';

            let rowHtml = '<tr>';
            cells.forEach((val, idx) => {
                const colKey = normHeaders[idx] || '';
                let isValid = true;
                let errMsg = '';
                let displayVal = val;

                // VAPT #1: a blank password is generated randomly by the server on upload
                const isEmptyCsv = (!val || val.trim().length === 0);
                const isAutoPwdCsv = colKey.includes('pass') && isEmptyCsv;
                const isOptionalCsvCol = (
                    isAutoPwdCsv ||
                    colKey.includes('course') ||
                    colKey === 'dob' || colKey.includes('dateofbirth') || colKey.includes('birthdate') || colKey.includes('birthday') ||
                    colKey === 'doj' || colKey.includes('joining') || colKey.includes('joindate') ||
                    colKey.includes('academicyear') || colKey.includes('acadyear')
                );

                if (isEmptyCsv && isOptionalCsvCol) {
                    isValid = true;
                    displayVal = isAutoPwdCsv ? 'Auto-generated on upload' : '';
                } else if (isEmptyCsv) {
                    isValid = false;
                    errMsg = 'Required field missing: this field cannot be blank';
                } else if (colKey.includes('user')) {
                    if (val.length < 3 || val.length > 50 || !/^[a-zA-Z0-9._-]+$/.test(val)) {
                        isValid = false;
                        errMsg = 'Username must be 3-50 alphanumeric characters (dot, underscore, hyphen permitted)';
                    } else if (dupUsernames.has(val.toLowerCase())) {
                        isValid = false;
                        const uInfo = dupUserDetails[val.toLowerCase()];
                        const rowsInfo = (uInfo && uInfo.rows && uInfo.rows.length > 0) ? ` (Rows ${uInfo.rows.join(', ')})` : '';
                        errMsg = `Duplicate username detected: Identical username (${val}) is entered for multiple users in this file${rowsInfo}. Duplicate usernames are not allowed.`;
                    } else if (dbUsersMap[val.toLowerCase()]) {
                        isValid = false;
                        errMsg = `Username already registered in database: Username (${val}) is already present in the system. Duplicate usernames are not allowed.`;
                    }
                } else if (colKey.includes('pass')) {
                    const pwdChk = validatePasswordSecurityPolicy(val);
                    if (!pwdChk.isValid) {
                        isValid = false;
                        errMsg = 'Password must be at least 8 characters with uppercase, lowercase, number, and special symbol (e.g. Kq7#mPz2)';
                    }
                } else if (colKey.includes('first')) {
                    const sVal = val.trim();
                    if (sVal.length < 2 || sVal.length > 50) {
                        isValid = false;
                        errMsg = 'First Name / Initials must be 2-50 characters';
                    } else {
                        const otherVal = (lastColIdx !== -1 && cells[lastColIdx]) ? cells[lastColIdx].trim() : '';
                        if (otherVal && sVal.toLowerCase() === otherVal.toLowerCase()) {
                            isValid = false;
                            errMsg = `First Name and Last Name cannot contain the same value ('${sVal}').`;
                        } else if (otherVal) {
                            const fullN = sVal + ' ' + otherVal;
                            if (dupNames.has(fullN.toLowerCase())) {
                                isValid = false;
                                const nInfo = dupNameDetails[fullN.toLowerCase()];
                                const rowsInfo = (nInfo && nInfo.rows && nInfo.rows.length > 0) ? ` (Rows ${nInfo.rows.join(', ')})` : '';
                                errMsg = `Duplicate name detected: Identical First & Last Name (${fullN}) is entered for multiple users in this file${rowsInfo}. Duplicate names are not allowed.`;
                            }
                        }
                    }
                } else if (colKey.includes('last') || colKey.includes('rank')) {
                    const sVal = val.trim();
                    if (sVal.length < 2 || sVal.length > 50) {
                        isValid = false;
                        errMsg = 'Last Name / Rank must be 2-50 characters';
                    } else {
                        const otherVal = (firstColIdx !== -1 && cells[firstColIdx]) ? cells[firstColIdx].trim() : '';
                        if (otherVal && sVal.toLowerCase() === otherVal.toLowerCase()) {
                            isValid = false;
                            errMsg = `First Name and Last Name cannot contain the same value ('${sVal}').`;
                        } else if (otherVal) {
                            const fullN = otherVal + ' ' + sVal;
                            if (dupNames.has(fullN.toLowerCase())) {
                                isValid = false;
                                const nInfo = dupNameDetails[fullN.toLowerCase()];
                                const rowsInfo = (nInfo && nInfo.rows && nInfo.rows.length > 0) ? ` (Rows ${nInfo.rows.join(', ')})` : '';
                                errMsg = `Duplicate name detected: Identical First & Last Name (${fullN}) is entered for multiple users in this file${rowsInfo}. Duplicate names are not allowed.`;
                            }
                        }
                    }
                } else if (colKey.includes('email')) {
                    const sVal = val.trim();
                    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(sVal)) {
                        isValid = false;
                        errMsg = 'Valid official email address is required (e.g. officer@amc.gov.in)';
                    } else if (dupEmails.has(sVal.toLowerCase())) {
                        isValid = false;
                        const eInfo = dupEmailDetails[sVal.toLowerCase()];
                        const rowsInfo = (eInfo && eInfo.rows && eInfo.rows.length > 0) ? ` (Rows ${eInfo.rows.join(', ')})` : '';
                        errMsg = `Duplicate official email detected: Identical email (${sVal}) is entered for multiple users in this file${rowsInfo}. Each user must have a unique email address.`;
                    } else if (dbEmailsMap[sVal.toLowerCase()]) {
                        isValid = false;
                        errMsg = `Official email already registered in database: Identical email (${sVal}) is already registered to user "${dbEmailsMap[sVal.toLowerCase()]}". Each user must have a unique email address.`;
                    }
                } else if (colKey.includes('mobile') || colKey.includes('phone') || colKey.includes('contact')) {
                    const cleanPhone = val.replace(/\D/g, '');
                    if (cleanPhone.length < 10 || cleanPhone.length > 15) {
                        isValid = false;
                        errMsg = 'Mobile number must contain at least 10 valid digits';
                    } else {
                        const norm10 = cleanPhone.slice(-10);
                        if (dupMobiles.has(norm10)) {
                            isValid = false;
                            const dInfo = dupDetails[norm10];
                            const uList = (dInfo && dInfo.usernames && dInfo.usernames.length > 0) ? dInfo.usernames.join(', ') : 'multiple rows';
                            errMsg = `Duplicate mobile number detected: Identical number (${val}) is used by multiple users (${uList}). Mobile numbers must be unique across all accounts.`;
                        } else if (dbMobilesMap[norm10]) {
                            isValid = false;
                            errMsg = `Mobile number already registered in database: Identical number (${val}) is already registered to user "${dbMobilesMap[norm10]}". Mobile numbers must be unique across all accounts.`;
                        }
                    }
                } else if (colKey.includes('status') || colKey.includes('suspend') || colKey.includes('active')) {
                    const s = val.toLowerCase();
                    if (!['yes', 'no', 'y', 'n', 'active', 'suspended', 'inactive', 'deactive', 'permanently suspended', '0', '1'].includes(s)) {
                        isValid = false;
                        errMsg = "Active Status must be 'Yes' (Active) or 'No' (Deactive)";
                    }
                } else if (colKey.includes('role') || colKey.includes('perm')) {
                    const roleChk = validateRoleValue(val);
                    if (!roleChk.isValid) {
                        isValid = false;
                        errMsg = 'Role must be student (Student Officer), courseadmin (Course Admin), or instituteadmin (Institute Admin)';
                    }
                } else if (colKey.includes('course')) {
                    isValid = true;
                }

                if (!isValid) {
                    totalInvalidCells++;
                    if (colKey.includes('pass')) warningReasons.add('Password policy');
                    else if (colKey.includes('role') || colKey.includes('perm')) warningReasons.add('Role / Permissions');
                    else if (colKey.includes('email')) warningReasons.add('Duplicate/invalid email address');
                    else if (colKey.includes('mobile') || colKey.includes('phone') || colKey.includes('contact')) warningReasons.add('Duplicate/invalid mobile number');
                    else if (colKey.includes('user')) {
                        if (dupUsernames.has(val.toLowerCase())) warningReasons.add('Duplicate usernames');
                        else warningReasons.add('Username format');
                    }
                    else if (colKey.includes('first') || colKey.includes('last')) {
                        const otherVal = colKey.includes('first') ? ((lastColIdx !== -1 && cells[lastColIdx]) ? cells[lastColIdx].trim() : '') : ((firstColIdx !== -1 && cells[firstColIdx]) ? cells[firstColIdx].trim() : '');
                        if (otherVal && val.trim().toLowerCase() === otherVal.toLowerCase()) {
                            warningReasons.add('Identical First & Last Name in same row');
                        } else {
                            warningReasons.add('Duplicate/invalid name fields');
                        }
                    }
                    else if (colKey.includes('status')) warningReasons.add('Active status');
                    else if (colKey.includes('course')) warningReasons.add('Assigned courses');
                    else warningReasons.add('Required fields');
                }

                const cellClass = !isValid
                    ? 'bulk-cell-invalid'
                    : (idx === 0 ? 'bulk-cell-first' : '');

                const maskVal = (colKey.includes('pass') && displayVal) ? '••••••••' : displayVal;
                const fallbackEmptyCsv = isOptionalCsvCol ? '' : 'EMPTY *';
                rowHtml += `<td class="${cellClass}" title="${safeEsc(errMsg || 'Valid')}">${safeEsc(maskVal || fallbackEmptyCsv)}${!isValid ? ' ⚠️' : ''}</td>`;
            });
            rowHtml += '</tr>';
            rowHtmls.push(rowHtml);
        });
        window.setBulkPreviewRows(rowHtmls);

        const hasAnyCsvDups = window.selectedBulkFileHasDuplicateUsernames || window.selectedBulkFileHasSameFirstLastName || window.selectedBulkFileHasDuplicateNames || window.selectedBulkFileHasDuplicateEmails || window.selectedBulkFileHasDuplicateMobiles;

        if (hasAnyCsvDups) {
            const dupParts = [];
            if (window.selectedBulkFileHasDuplicateUsernames) {
                dupParts.push(`Duplicate / already registered usernames: [${window.selectedBulkFileDuplicateUsernamesList.join(', ')}]`);
            }
            if (window.selectedBulkFileHasSameFirstLastName) {
                dupParts.push(`Identical First & Last Name: [${window.selectedBulkFileSameFirstLastNameList.join(', ')}]`);
            }
            if (window.selectedBulkFileHasDuplicateNames) {
                dupParts.push(`Duplicate officer names: [${window.selectedBulkFileDuplicateNamesList.join(', ')}]`);
            }
            if (window.selectedBulkFileHasDuplicateEmails) {
                dupParts.push(`Duplicate / already registered emails: [${window.selectedBulkFileDuplicateEmailsList.join(', ')}]`);
            }
            if (window.selectedBulkFileHasDuplicateMobiles) {
                dupParts.push(`Duplicate / already registered mobile numbers: [${window.selectedBulkFileDuplicateMobilesList.join(', ')}]`);
            }
            summary.innerHTML = `<span class="bulk-summary-msg is-error">⚠️ Detected ${totalRows} data row(s). Validation Error: Duplicate values detected: ${safeEsc(dupParts.join('; '))}. Duplicate entries are strictly not allowed.</span>`;
        } else if (totalInvalidCells > 0) {
            const reasonStr = Array.from(warningReasons).join(', ');
            summary.innerHTML = `<span class="bulk-summary-msg is-error">⚠️ Detected ${totalRows} data row(s). Validation warnings detected in ${safeEsc(reasonStr || 'highlighted fields')}.</span>`;
        } else {
            summary.innerHTML = `<span class="bulk-summary-msg is-success">✓ Detected ${totalRows} data row(s). All required columns, unique usernames, unique names, unique emails, and unique mobile numbers verified.</span>`;
        }
        window.syncBulkSubmitButtonState(hasAnyCsvDups || totalInvalidCells > 0);
        preview.style.display = 'block';
    }

    window.submitBulkUserUpload = async function() {
        if (!selectedBulkUserFile) {
            if (typeof showToast === 'function') showToast('Please select a spreadsheet file first', 'error');
            return;
        }

        const submitBtn = document.getElementById('btn-submit-bulk-upload');
        const statusBox = document.getElementById('bulk-upload-status');

        const safeEsc = typeof esc === 'function' ? esc : function(s) {
            const d = document.createElement('div');
            d.textContent = s;
            return d.innerHTML;
        };

        const hasDupUser = !!window.selectedBulkFileHasDuplicateUsernames;
        const hasSameName = !!window.selectedBulkFileHasSameFirstLastName;
        const hasDupName = !!window.selectedBulkFileHasDuplicateNames;
        const hasDupEmail = !!window.selectedBulkFileHasDuplicateEmails;
        const hasDupMob = !!window.selectedBulkFileHasDuplicateMobiles;

        if (hasDupUser || hasSameName || hasDupName || hasDupEmail || hasDupMob) {
            const errParts = [];
            if (hasDupUser) {
                const uList = (window.selectedBulkFileDuplicateUsernamesList || []).join(', ');
                errParts.push(`Duplicate usernames (${uList})`);
            }
            if (hasSameName) {
                const snList = (window.selectedBulkFileSameFirstLastNameList || []).join(', ');
                errParts.push(`Identical First & Last Names within row (${snList})`);
            }
            if (hasDupName) {
                const nList = (window.selectedBulkFileDuplicateNamesList || []).join(', ');
                errParts.push(`Duplicate user names (${nList})`);
            }
            if (hasDupEmail) {
                const eList = (window.selectedBulkFileDuplicateEmailsList || []).join(', ');
                errParts.push(`Duplicate official emails (${eList})`);
            }
            if (hasDupMob) {
                const mList = (window.selectedBulkFileDuplicateMobilesList || []).join(', ');
                errParts.push(`Duplicate mobile numbers (${mList})`);
            }

            const errMsg = `Import blocked: ${errParts.join('; ')} detected. Each officer must have distinct names, unique username, official email, and mobile number. Duplicate entries are strictly not allowed. Please resolve duplicate values in your spreadsheet and upload again.`;

            if (statusBox) {
                statusBox.className = 'bulk-status-box is-error';
                statusBox.style.display = 'block';
                statusBox.innerHTML = `
                    <div style="font-weight: 700; margin-bottom: 0.35rem;">⚠️ Cannot Import Spreadsheet</div>
                    <div style="font-size: 0.82rem; line-height: 1.4;">${safeEsc(errMsg)}</div>
                `;
            }
            if (typeof showToast === 'function') {
                showToast(`Duplicate values detected. Import blocked.`, 'error');
            }
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.innerHTML = `
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
                    <span>Import Users</span>
                `;
            }
            return;
        }

        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.innerHTML = `
                <svg class="spinner" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="animation: spin 1s linear infinite;"><circle cx="12" cy="12" r="10" stroke-opacity="0.25"></circle><path d="M12 2a10 10 0 0 1 10 10" stroke-linecap="round"></path></svg>
                <span>Importing Users...</span>
            `;
        }

        if (statusBox) {
            statusBox.className = 'bulk-status-box is-info';
            statusBox.style.display = 'block';
            statusBox.innerHTML = 'Uploading and processing spreadsheet records...';
        }

        try {
            const formData = new FormData();
            formData.append('file', selectedBulkUserFile);

            const token = (typeof csrfToken !== 'undefined' && csrfToken) ? csrfToken : (sessionStorage.getItem('ek_csrf_token') || '');
            const headers = {};
            if (token) {
                headers['X-CSRF-Token'] = token;
            }

            const res = await fetch('/api/users/bulk-upload', {
                method: 'POST',
                headers: headers,
                body: formData
            });

            const data = await res.json();

            if (data.status === 'success') {
                const generatedCreds = data.data?.generated_credentials || [];
                if (generatedCreds.length > 0 && typeof window.showOneTimeCredentials === 'function') {
                    window.showOneTimeCredentials(generatedCreds, `Temporary passwords for ${generatedCreds.length} new user(s)`);
                }
                const count = data.data?.created_count || 0;
                const skipped = data.data?.skipped_count || 0;
                const errors = data.data?.error_count || 0;
                const errList = data.data?.errors || [];

                let errHtml = '';
                if (errList.length > 0) {
                    const visibleErrs = errList.slice(0, 100);
                    errHtml = `
                        <div class="bulk-status-errors-list">
                            <div style="font-weight: 700; margin-bottom: 0.35rem;">⚠️ Rejected Record(s) Details:</div>
                            ${visibleErrs.map(e => `<div style="margin-bottom: 3px; line-height: 1.35;">• Row ${safeEsc(e.row || e.line || '?')}${e.username ? ` (User: <strong>${safeEsc(e.username)}</strong>)` : ''}: ${safeEsc(e.error || '')}</div>`).join('')}
                            ${errList.length > 100 ? `<div style="margin-top: 4px; font-style: italic; color: var(--text-muted);">...and ${errList.length - 100} more errors.</div>` : ''}
                        </div>
                    `;
                }

                if (statusBox) {
                    if (errors > 0 && count === 0) {
                        statusBox.className = 'bulk-status-box is-error';
                        statusBox.innerHTML = `
                            <div style="font-weight: 700; margin-bottom: 0.35rem;">❌ ${safeEsc(data.message)}</div>
                            <div style="font-size: 0.78rem;">
                                • Created: <strong>${count}</strong> |
                                • Skipped (Duplicates): <strong>${skipped}</strong> |
                                • Rejected Errors: <strong>${errors}</strong>
                            </div>
                            ${errHtml}
                        `;
                    } else if (errors > 0) {
                        statusBox.className = 'bulk-status-box is-warning';
                        statusBox.innerHTML = `
                            <div style="font-weight: 700; margin-bottom: 0.35rem;">⚠️ ${safeEsc(data.message)}</div>
                            <div style="font-size: 0.78rem;">
                                • Created: <strong>${count}</strong> |
                                • Skipped (Duplicates): <strong>${skipped}</strong> |
                                • Rejected Errors: <strong>${errors}</strong>
                            </div>
                            ${errHtml}
                        `;
                    } else {
                        statusBox.className = 'bulk-status-box is-success';
                        statusBox.innerHTML = `
                            <div style="font-weight: 700; margin-bottom: 0.35rem;">✓ ${safeEsc(data.message)}</div>
                            <div style="font-size: 0.78rem;">
                                • Created: <strong>${count}</strong> |
                                • Skipped (Duplicates): <strong>${skipped}</strong> |
                                • Rejected Errors: <strong>0</strong>
                            </div>
                            ${errHtml}
                        `;
                    }
                }

                if (typeof showToast === 'function') {
                    if (errors > 0 && count > 0) {
                        showToast(`Import completed with ${errors} rejected record(s). Check details above.`, 'warning');
                    } else if (errors > 0) {
                        showToast(`Import rejected due to validation errors`, 'error');
                    } else {
                        showToast(data.message || `Successfully imported ${count} users`, 'success');
                    }
                }
                if (typeof loadUsers === 'function') loadUsers();
                const cancelBtn = document.getElementById('btn-cancel-bulk-upload');
                if (cancelBtn) cancelBtn.textContent = 'Close';

                if (submitBtn) {
                    submitBtn.style.display = 'inline-flex';
                    submitBtn.disabled = false;
                    submitBtn.dataset.state = 'completed';
                    submitBtn.innerHTML = `
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>
                        <span>Completed</span>
                    `;
                }
            } else {
                const errList = data.data?.errors || [];
                let errHtml = '';
                if (errList.length > 0) {
                    errHtml = `
                        <div class="bulk-status-errors-list">
                            <div style="font-weight: 700; margin-bottom: 0.35rem;">Detailed Errors:</div>
                            ${errList.map(e => `<div style="margin-bottom: 3px; line-height: 1.35;">• Row ${safeEsc(e.row || e.line || '?')}${e.username ? ` (User: <strong>${safeEsc(e.username)}</strong>)` : ''}: ${safeEsc(e.error || '')}</div>`).join('')}
                        </div>
                    `;
                }
                if (statusBox) {
                    statusBox.className = 'bulk-status-box is-error';
                    statusBox.innerHTML = `
                        <div style="font-weight: 700; margin-bottom: 0.35rem;"><strong>Error:</strong> ${safeEsc(data.message || 'Bulk upload failed')}</div>
                        ${errHtml}
                    `;
                }
                if (typeof showToast === 'function') showToast(data.message || 'Bulk upload failed', 'error');
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = `<span>Retry Import</span>`;
                }
            }
        } catch (e) {
            if (statusBox) {
                statusBox.className = 'bulk-status-box is-error';
                statusBox.innerHTML = `<strong>Connection error:</strong> ${safeEsc(e.message)}`;
            }
            if (typeof showToast === 'function') showToast('Connection error: ' + e.message, 'error');
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.innerHTML = `<span>Retry Import</span>`;
            }
        }
    };

    window.goToUserManagementFromBulk = function() {
        closeModal('modal-bulk-user-upload');
        if (typeof switchTab === 'function') {
            switchTab('users');
        }
        if (typeof loadUsers === 'function') {
            loadUsers();
        }
    };

    window.handleBulkActionClick = function() {
        const btn = document.getElementById('btn-submit-bulk-upload');
        if (btn && btn.dataset.state === 'completed') {
            goToUserManagementFromBulk();
        } else {
            submitBulkUserUpload();
        }
    };
