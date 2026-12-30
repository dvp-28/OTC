function normId(v) { return (v === null || v === undefined || v === 0 || v === "0") ? "" : String(v); }

/**
 * DRONACHARYA LMS - Authenticated Portal Logic
 * Role-based UI: Institute Admin | Course Admin | Student Officer
 * Connected to Moodle MySQL via /api/ endpoints
 */

let currentUser = null;
let courses = [];
let activeCourseId = null;
let allUsers = [];

// Central HTML sanitization & escaping utilities (SEC-D01)
function esc(str) {
    if (!str && str !== 0) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
const escapeHtml = esc;

function escJs(str) {
    if (!str && str !== 0) return '';
    return String(str)
        .replace(/\\/g, '\\\\')
        .replace(/'/g, "\\'")
        .replace(/"/g, '&quot;')
        .replace(/\n/g, ' ')
        .replace(/\r/g, '');
}

// Video player state variables
let activePlayingPptId = null;
let activePlayingPptTitle = '';
let isVideoPlaying = false;
let videoCurrentTime = 0;
let videoDuration = 1800; // 30 mins standard lecture duration
let videoPlaybackTimer = null;
let videoCanvasAnimId = null;
let canvasAnimTime = 0;
let currentLoadedPpts = [];
let activeMediaMode = 'simulated'; // 'video' | 'audio' | 'simulated'

let csrfToken = sessionStorage.getItem('ek_csrf_token') || '';

// Central request interceptor: attach anti-CSRF token to mutating requests (SEC-C01)
const _nativeFetch = window.fetch;
window.fetch = function(url, options = {}) {
    const opts = Object.assign({}, options);
    const method = (opts.method || 'GET').toUpperCase();
    if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) {
        const token = csrfToken || sessionStorage.getItem('ek_csrf_token') || '';
        if (token) {
            if (opts.headers instanceof Headers) {
                if (!opts.headers.has('X-CSRF-Token')) {
                    opts.headers.set('X-CSRF-Token', token);
                }
            } else if (Array.isArray(opts.headers)) {
                const hasToken = opts.headers.some(h => h[0].toLowerCase() === 'x-csrf-token');
                if (!hasToken) {
                    opts.headers.push(['X-CSRF-Token', token]);
                }
            } else {
                opts.headers = Object.assign({}, opts.headers, {
                    'X-CSRF-Token': token
                });
            }
        }
    }
    return _nativeFetch(url, opts);
};

document.addEventListener('DOMContentLoaded', () => {
    checkSession();
});

// ============================================================
// AUTH
// ============================================================
async function checkSession() {
    try {
        const res = await fetch('/api/session', { cache: 'no-store' });
        const data = await res.json();
        if (data.status === 'success' && data.data && data.must_change_password) {
            // VAPT #1: temporary password must be replaced first (handled on the login page)
            window.location.replace('/login.html');
            return;
        }
        if (data.status === 'success' && data.data) {
            currentUser = data.data;
            if (data.csrf_token) {
                csrfToken = data.csrf_token;
                sessionStorage.setItem('ek_csrf_token', csrfToken);
            }
            initPortal();
        } else {
            window.location.replace('/login.html');
        }
    } catch (e) {
        window.location.href = '/login.html';
    }
}

async function logout() {
    await fetch('/api/logout');
    window.location.href = '/login.html';
}

// Theme Engine (Dark / Light Mode - Matching Login Page)
let _themeToggling = false;

function toggleTheme(e) {
    if (e && typeof e.preventDefault === 'function') e.preventDefault();
    if (e && typeof e.stopPropagation === 'function') e.stopPropagation();
    if (_themeToggling) return;
    _themeToggling = true;
    setTimeout(() => { _themeToggling = false; }, 200);

    const currentTheme = document.documentElement.getAttribute('data-theme') || 'light';
    const newTheme = currentTheme === 'dark' ? 'light' : 'dark';
    localStorage.setItem('dronacharya_theme', newTheme);
    localStorage.setItem('ekalavya_theme', newTheme);
    applyTheme(newTheme);
}
window.toggleTheme = toggleTheme;

function initTheme() {
    const savedTheme = localStorage.getItem('dronacharya_theme') || localStorage.getItem('ekalavya_theme') || 'light';
    applyTheme(savedTheme);

    const themeBtn = document.getElementById('theme-toggle-btn');
    if (themeBtn) {
        themeBtn.onclick = toggleTheme;
    }
}

function applyTheme(theme) {
    if (theme === 'light') {
        document.documentElement.setAttribute('data-theme', 'light');
        document.body.classList.add('theme-light');
        document.body.classList.remove('theme-dark');
    } else {
        document.documentElement.setAttribute('data-theme', 'dark');
        document.body.classList.add('theme-dark');
        document.body.classList.remove('theme-light');
    }

    // Action label: In dark mode, show "Light" (action to switch to light).
    // In light mode, show "Dark" (action to switch to dark).
    const label = document.getElementById('theme-label-text');
    if (label) label.textContent = theme === 'dark' ? 'Light' : 'Dark';

    const menuText = document.getElementById('menu-theme-text');
    if (menuText) menuText.textContent = theme === 'dark' ? 'Light' : 'Dark';

    const toggleBtn = document.getElementById('theme-toggle-btn');
    if (toggleBtn) {
        toggleBtn.setAttribute('title', theme === 'dark' ? 'Switch to Light Theme' : 'Switch to Dark Theme');
        if (theme === 'dark') {
            toggleBtn.classList.remove('active');
        } else {
            toggleBtn.classList.add('active');
        }
    }
}

// ============================================================
// TIME FORMAT ENGINE (24-Hour Military Format System-Wide)
// ============================================================
let currentLoadedCanUpload = false;

function getTimeFormat() {
    return '24h';
}

function setTimeFormat(format) {
    localStorage.setItem('otc_time_format', '24h');
    try {
        document.cookie = `otc_time_format=24h; path=/; max-age=31536000; SameSite=Lax`;
    } catch (e) {}
    refreshAllFormattedTimes();
}
window.setTimeFormat = setTimeFormat;

function toggleTimeFormat() {
    setTimeFormat('24h');
}
window.toggleTimeFormat = toggleTimeFormat;

function applyTimeFormatUI(format) {
    // 24-hour time format is permanently enforced system-wide
}

function formatTimeOnly(dateObj) {
    const d = (dateObj instanceof Date) ? dateObj : new Date(dateObj);
    if (isNaN(d.getTime())) return '';
    const hours = d.getHours();
    const minutes = String(d.getMinutes()).padStart(2, '0');
    const hStr = String(hours).padStart(2, '0');
    return `${hStr}:${minutes}`;
}

function formatDateTime(val) {
    if (!val) return '-';
    let d;
    if (typeof val === 'number') {
        d = new Date(val > 1e11 ? val : val * 1000);
    } else if (typeof val === 'string') {
        const trimmed = val.trim();
        if (/^\d+$/.test(trimmed)) {
            const num = Number(trimmed);
            d = new Date(num > 1e11 ? num : num * 1000);
        } else {
            d = new Date(trimmed.replace(',', ''));
            if (isNaN(d.getTime())) {
                d = new Date(trimmed);
            }
        }
    } else if (val instanceof Date) {
        d = val;
    }

    if (!d || isNaN(d.getTime())) {
        return val;
    }

    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const day = String(d.getDate()).padStart(2, '0');
    const month = months[d.getMonth()];
    const year = d.getFullYear();
    const timeStr = formatTimeOnly(d);

    return `${day} ${month} ${year}, ${timeStr}`;
}
function normalizeDobForInput(val) {
    if (!val) return '';
    const str = String(val).trim();
    if (!str || str === '-') return '';
    const ymd = str.match(/^(\d{4})-(\d{1,2})-(\d{1,2})$/);
    if (ymd) {
        return `${ymd[1]}-${ymd[2].padStart(2, '0')}-${ymd[3].padStart(2, '0')}`;
    }
    const dmy = str.match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/);
    if (dmy) {
        return `${dmy[3]}-${dmy[2].padStart(2, '0')}-${dmy[1].padStart(2, '0')}`;
    }
    const parsed = new Date(str);
    if (!isNaN(parsed.getTime())) {
        const y = parsed.getFullYear();
        const m = String(parsed.getMonth() + 1).padStart(2, '0');
        const d = String(parsed.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
    }
    return '';
}
function formatDateOnly(val) {
    if (!val) return '-';
    const str = String(val).trim();
    if (!str || str === '-') return '-';
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const ymd = str.match(/^(\d{4})-(\d{1,2})-(\d{1,2})$/);
    if (ymd) {
        const mIdx = parseInt(ymd[2], 10) - 1;
        if (mIdx >= 0 && mIdx < 12) {
            return `${ymd[3].padStart(2, '0')} ${months[mIdx]} ${ymd[1]}`;
        }
    }
    const dmy = str.match(/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/);
    if (dmy) {
        const mIdx = parseInt(dmy[2], 10) - 1;
        if (mIdx >= 0 && mIdx < 12) {
            return `${dmy[1].padStart(2, '0')} ${months[mIdx]} ${dmy[3]}`;
        }
    }
    const d = new Date(str);
    if (isNaN(d.getTime())) return str;
    return `${String(d.getDate()).padStart(2, '0')} ${months[d.getMonth()]} ${d.getFullYear()}`;
}
window.formatDateTime = formatDateTime;
window.formatTimeOnly = formatTimeOnly;
window.formatDateOnly = formatDateOnly;

function refreshAllFormattedTimes() {
    document.querySelectorAll('.ppt-time-val').forEach(el => {
        const rawTime = el.getAttribute('data-raw-time');
        if (rawTime) {
            el.textContent = formatDateTime(rawTime);
        }
    });

    if (Array.isArray(currentLoadedPpts) && currentLoadedPpts.length > 0) {
        renderCoursePpts(currentLoadedPpts, currentLoadedCanUpload);
    }
}

function initTimeFormat() {
    const saved = getTimeFormat();
    applyTimeFormatUI(saved);
}

// Immediately initialize theme and time format on script load
initTheme();
initTimeFormat();

// ============================================================
// INIT PORTAL
// ============================================================
function initPortal() {
    initTheme();
    initTimeFormat();
    renderUserHeader();
    applyRoleUI();
    updateOfficerWatermark();
    setupTabs();
    setupFilters();
    setupVideoPlayerEvents();

    // Prevent browser Back button from navigating back to Login page after authentication
    if (window.history && typeof window.history.replaceState === 'function') {
        try {
            window.history.replaceState({ lmsAuth: true }, '', window.location.href);
            window.history.pushState({ lmsAuth: true }, '', window.location.href);
            if (!window._lmsPopstateBound) {
                window._lmsPopstateBound = true;
                window.addEventListener('popstate', () => {
                    if (typeof currentUser !== 'undefined' && currentUser) {
                        window.history.pushState({ lmsAuth: true }, '', window.location.href);
                    }
                });
                const armHistoryGuardOnGesture = () => {
                    if (typeof currentUser !== 'undefined' && currentUser) {
                        try {
                            window.history.pushState({ lmsAuth: true }, '', window.location.href);
                        } catch (_) {}
                    }
                };
                window.addEventListener('pointerdown', armHistoryGuardOnGesture, { once: true });
                window.addEventListener('keydown', armHistoryGuardOnGesture, { once: true });
            }
        } catch (_) {}
    }
    loadDashboardData();
    loadCourses();
    loadAcademicYears();
    initCommandersSlider();

    const phoneInput = document.getElementById('user-form-phone');
    if (phoneInput && !phoneInput.dataset.bound) {
        phoneInput.dataset.bound = 'true';
        phoneInput.addEventListener('input', (e) => {
            const digitsOnly = e.target.value.replace(/\D/g, '').slice(0, 10);
            if (e.target.value !== digitsOnly) {
                e.target.value = digitsOnly;
            }
        });
        phoneInput.addEventListener('blur', () => {
            const val = phoneInput.value.trim();
            if (val) {
                const cleaned = formatMobileNumber(val);
                phoneInput.value = (cleaned && cleaned !== '-') ? cleaned : '';
            }
        });
    }
}

// Dynamic Officer Visual Identification Watermark Overlay (SEC-F03)
function updateOfficerWatermark() {
    const wm = document.getElementById('dynamic-officer-watermark');
    if (!wm || !currentUser) return;
    const now = new Date().toISOString().split('T')[0];
    const userRole = esc(currentUser.role || 'Officer');
    const uName = esc(currentUser.username || '').toUpperCase();
    const full = esc(`${currentUser.firstname || ''} ${currentUser.lastname || ''}`);
    const text = `DRONACHARYA LMS // ${uName} (${full} - ${userRole}) // OTC AMC CENTRE // ${now}`;
    wm.innerHTML = `
        <div style="transform: rotate(-12deg); transform-origin: center; white-space: nowrap; margin-left: -5%;">${text}</div>
        <div style="transform: rotate(-12deg); transform-origin: center; white-space: nowrap; margin-left: 10%;">${text}</div>
        <div style="transform: rotate(-12deg); transform-origin: center; white-space: nowrap; margin-left: -15%;">${text}</div>
    `;
}

function renderUserHeader() {
    const initials = (currentUser.firstname[0] || '') + (currentUser.lastname[0] || '');
    const fullName = currentUser.firstname + ' ' + currentUser.lastname;
    const fullDisplayName = fullName + ' (' + currentUser.username + ')';

    const avatarEl = document.getElementById('user-avatar');
    if (avatarEl) avatarEl.textContent = initials;

    const menuAvatarEl = document.getElementById('menu-avatar');
    if (menuAvatarEl) menuAvatarEl.textContent = initials;

    const nameEl = document.getElementById('user-display-name');
    if (nameEl) nameEl.textContent = fullDisplayName;

    const menuNameEl = document.getElementById('menu-user-name');
    if (menuNameEl) menuNameEl.textContent = fullDisplayName;

    const badge = document.getElementById('user-role-badge');
    if (badge) {
        badge.textContent = currentUser.role_label;
        if (currentUser.role === 'instituteadmin') {
            badge.className = 'role-badge-header inst';
        } else if (currentUser.role === 'courseadmin') {
            badge.className = 'role-badge-header course';
        } else {
            badge.className = 'role-badge-header student';
        }
    }
}

function toggleSettingsMenu(e) {
    if (e) e.stopPropagation();
    const popup = document.getElementById('settings-menu-popup');
    if (popup) popup.classList.toggle('visible');
}

function closeSettingsMenu() {
    const popup = document.getElementById('settings-menu-popup');
    if (popup) popup.classList.remove('visible');
}

document.addEventListener('click', (e) => {
    const userWrapper = document.getElementById('settings-trigger')?.closest('.settings-dropdown-wrapper');
    if (userWrapper && !userWrapper.contains(e.target)) {
        closeSettingsMenu();
    }
});

function applyRoleUI() {
    const canEdit = currentUser.can_edit;
    const isInstAdmin = currentUser.role === 'instituteadmin';
    const isStudent = currentUser.role === 'student';

    // Hide Course Setup section from Student Officer accounts
    const courseSetupBtn = document.getElementById('menu-item-course-setup');
    if (courseSetupBtn) courseSetupBtn.style.display = isStudent ? 'none' : '';
    const setupSection = document.getElementById('menu-section-setup');
    if (setupSection) setupSection.style.display = isStudent ? 'none' : '';
    const setupDivider = document.getElementById('menu-divider-setup');
    if (setupDivider) setupDivider.style.display = isStudent ? 'none' : '';

    // Show user management tabs, Wi-Fi Air-Gap Security menu item, and commander portrait upload exclusively for institute admin
    if (isInstAdmin) {
        document.querySelectorAll('.tab-admin-only, .menu-admin-only').forEach(el => el.style.display = '');
        const addCourseBtnWrapper = document.getElementById('inst-add-course-btn-wrapper');
        if (addCourseBtnWrapper) addCourseBtnWrapper.style.display = 'block';
    }

    // Unified Image Management icon (Add & Delete) for Previous & Current Commanders (Institute Admin only)
    const cmdManageWrapper = document.getElementById('cmd-manage-wrapper');
    if (cmdManageWrapper) {
        cmdManageWrapper.style.display = isInstAdmin ? 'inline-flex' : 'none';
    }
    const currCmdManageWrapper = document.getElementById('curr-cmd-manage-wrapper');
    if (currCmdManageWrapper) {
        currCmdManageWrapper.style.display = isInstAdmin ? 'inline-flex' : 'none';
    }
    const currCmdEditBioBtn = document.getElementById('btn-edit-current-commander-bio');
    if (currCmdEditBioBtn) {
        currCmdEditBioBtn.style.display = isInstAdmin ? 'inline-flex' : 'none';
    }

    // Section additions removed - sidebar acts as YouTube playlist for course presentations

    // Adjust resume banner text based on role (if banner exists)
    const resumeTagEl = document.getElementById('resume-tag-text');
    if (resumeTagEl) {
        if (isInstAdmin) {
            resumeTagEl.textContent = 'INSTITUTE OVERVIEW • ALL 7 COURSES';
        } else if (currentUser.role === 'courseadmin') {
            resumeTagEl.textContent = 'COURSE ADMIN • ASSIGNED COURSES';
        }
    }
}

// ============================================================
// TABS & GLOBAL PAGE NAVIGATION (Back / Next)
// ============================================================
let tabOrder = ['home', 'dashboard', 'courses', 'classroom', 'users'];
let navHistory = ['home'];
let currentHistoryIndex = 0;

function setupTabs() {
    document.querySelectorAll('.tab-btn').forEach(btn => {
        btn.addEventListener('click', () => switchTab(btn.dataset.tab));
    });
    updateNavButtonsState();
    updateBreadcrumb('home');
}

function switchTab(tabId, pushHistory = true) {
    if (!tabOrder.includes(tabId)) return;

    document.querySelectorAll('.tab-btn').forEach(b =>
        b.classList.toggle('active', b.dataset.tab === tabId));
    document.querySelectorAll('.tab-pane').forEach(p =>
        p.classList.toggle('active', p.id === 'tab-' + tabId));

    if (pushHistory) {
        if (currentHistoryIndex < navHistory.length - 1) {
            navHistory = navHistory.slice(0, currentHistoryIndex + 1);
        }
        if (navHistory[navHistory.length - 1] !== tabId) {
            navHistory.push(tabId);
            currentHistoryIndex = navHistory.length - 1;
        }
    }

    updateNavButtonsState();
    updateBreadcrumb(tabId);

    if (tabId === 'users' && currentUser.role === 'instituteadmin') {
        loadUsers();
    }
}

function goBack() {
    if (currentHistoryIndex > 0) {
        currentHistoryIndex--;
        switchTab(navHistory[currentHistoryIndex], false);
    } else {
        const activeTab = document.querySelector('.tab-btn.active')?.dataset.tab || 'home';
        let idx = tabOrder.indexOf(activeTab);
        if (idx > 0) {
            switchTab(tabOrder[idx - 1], false);
        }
    }
}

function goNext() {
    if (currentHistoryIndex < navHistory.length - 1) {
        currentHistoryIndex++;
        switchTab(navHistory[currentHistoryIndex], false);
    } else {
        const activeTab = document.querySelector('.tab-btn.active')?.dataset.tab || 'home';
        let idx = tabOrder.indexOf(activeTab);
        if (idx < tabOrder.length - 1) {
            let nextTab = tabOrder[idx + 1];
            if (nextTab === 'users' && currentUser.role !== 'instituteadmin') {
                return;
            }
            switchTab(nextTab, false);
        }
    }
}

function updateNavButtonsState() {
    const backBtn = document.getElementById('btn-global-back');
    const nextBtn = document.getElementById('btn-global-next');
    const activeTab = document.querySelector('.tab-btn.active')?.dataset.tab || 'home';
    
    const canGoBack = currentHistoryIndex > 0 || tabOrder.indexOf(activeTab) > 0;
    const maxIdx = (currentUser && currentUser.role !== 'instituteadmin') ? tabOrder.indexOf('classroom') : tabOrder.length - 1;
    const canGoNext = currentHistoryIndex < navHistory.length - 1 || tabOrder.indexOf(activeTab) < maxIdx;

    if (backBtn) backBtn.disabled = !canGoBack;
    if (nextBtn) nextBtn.disabled = !canGoNext;
}

function updateBreadcrumb(tabId) {
    const el = document.getElementById('page-breadcrumb-text');
    if (!el) return;
    const names = {
        'home': 'Home Portal Overview',
        'dashboard': 'Dashboard Overview',
        'courses': 'Course Setup',
        'classroom': 'Classroom Player & Content',
        'users': 'User Management & Batches'
    };
    el.textContent = names[tabId] || tabId.toUpperCase();
}

// ============================================================
// FILTERS
// ============================================================
let currentCoursesViewMode = localStorage.getItem('courses_view_mode') || 'grid';
let appliedCoursesFilter = 'all';

function setupFilters() {
    const courseSelect = document.getElementById('courses-filter-select');
    if (courseSelect) {
        courseSelect.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                applyCourseSelectFilter();
            }
        });
    }
    initCoursesViewMode();
}

function initCoursesViewMode() {
    setCoursesViewMode(currentCoursesViewMode, false);
}

function setCoursesViewMode(mode, triggerRender = true) {
    currentCoursesViewMode = (mode === 'list') ? 'list' : 'grid';
    try {
        localStorage.setItem('courses_view_mode', currentCoursesViewMode);
    } catch (e) { /* ignore storage error */ }

    const gridBtn = document.getElementById('btn-view-grid');
    const listBtn = document.getElementById('btn-view-list');
    const gridEl = document.getElementById('courses-grid');

    if (gridBtn && listBtn) {
        if (currentCoursesViewMode === 'list') {
            listBtn.classList.add('active');
            listBtn.setAttribute('aria-pressed', 'true');
            gridBtn.classList.remove('active');
            gridBtn.setAttribute('aria-pressed', 'false');
        } else {
            gridBtn.classList.add('active');
            gridBtn.setAttribute('aria-pressed', 'true');
            listBtn.classList.remove('active');
            listBtn.setAttribute('aria-pressed', 'false');
        }
    }

    if (gridEl) {
        if (currentCoursesViewMode === 'list') {
            gridEl.classList.add('courses-list-mode');
        } else {
            gridEl.classList.remove('courses-list-mode');
        }
    }

    if (triggerRender) {
        renderCourses(appliedCoursesFilter || 'all');
    }
}

function applyCourseSelectFilter() {
    const sel = document.getElementById('courses-filter-select');
    if (!sel) return;
    const val = sel.value || 'all';
    appliedCoursesFilter = val;
    coursesCurrentPage = 1;
    renderCourses(val);
    const rmBtn = document.getElementById('btn-remove-course-filters');
    if (rmBtn) {
        rmBtn.style.display = (val !== 'all') ? 'inline-block' : 'none';
    }
}
window.applyCourseSelectFilter = applyCourseSelectFilter;

function resetCourseSelectFilter() {
    const sel = document.getElementById('courses-filter-select');
    if (sel) {
        sel.value = 'all';
    }
    appliedCoursesFilter = 'all';
    coursesCurrentPage = 1;
    renderCourses('all');
    const rmBtn = document.getElementById('btn-remove-course-filters');
    if (rmBtn) {
        rmBtn.style.display = 'none';
    }
}
window.resetCourseSelectFilter = resetCourseSelectFilter;

// ============================================================
// DASHBOARD DATA
// ============================================================
async function loadDashboardData() {
    try {
        const res = await fetch('/api/status');
        const data = await res.json();
        if (data.status === 'success') {
            const mc = document.getElementById('metric-courses');
            if (mc) mc.textContent = data.data.stats.courses;
            const mch = document.getElementById('metric-cohorts');
            if (mch) mch.textContent = data.data.stats.cohorts;
        }
    } catch (e) { /* silent */ }

    // Set resume banner from first enrolled course (if banner exists)
    if (currentUser.enrolled_courses && currentUser.enrolled_courses.length > 0) {
        const first = currentUser.enrolled_courses[0];
        const rName = document.getElementById('resume-course-name');
        if (rName) rName.textContent = first.shortname + ' - ' + first.fullname;
        const rMod = document.getElementById('resume-module-text');
        if (rMod) rMod.textContent = 'Continue your training in ' + first.fullname;
        const rBar = document.getElementById('resume-progress-bar');
        if (rBar) rBar.style.width = '29%';
        activeCourseId = normId(first.id);
    } else {
        const rName = document.getElementById('resume-course-name');
        if (rName) rName.textContent = 'No courses assigned';
        const rMod = document.getElementById('resume-module-text');
        if (rMod) rMod.textContent = 'Contact your Institute Admin for course enrolment.';
    }
}

// ============================================================
// COURSES & CATEGORIES
// ============================================================
let courseCategories = [];

async function loadCategories() {
    try {
        const res = await fetch('/api/categories');
        const data = await res.json();
        if (data.status === 'success' && Array.isArray(data.data)) {
            courseCategories = data.data;
            populateCategoryDropdowns();
        }
    } catch (e) {
        console.warn('Failed to load categories:', e);
    }
}

function populateCategoryDropdowns() {
    // 1. Update Courses Filter Dropdown (#courses-filter-select)
    const filterSelect = document.getElementById('courses-filter-select');
    if (filterSelect) {
        const currentVal = filterSelect.value || 'all';
        const isRestrictedRole = currentUser && (currentUser.role === 'student' || currentUser.role === 'courseadmin');
        let assignedCatIds = null;
        if (isRestrictedRole) {
            const userAssignedIds = (currentUser.assigned_courses && currentUser.assigned_courses.length > 0)
                ? currentUser.assigned_courses.map(normId)
                : (currentUser.role === 'student' ? (currentUser.enrolled_courses || []).map(c => normId(c.id)) : []);
            const visibleCourseList = (courses || []).filter(c => {
                if (currentUser.role === 'student' && Number(c.visible) === 0) return false;
                return userAssignedIds.includes(normId(c.id)) || Boolean(c.can_edit);
            });
            assignedCatIds = new Set(
                visibleCourseList
                    .map(c => String(c.category_id || c.category || ''))
                    .filter(Boolean)
            );
        }

        let html = '<option value="all">All Courses</option>';
        courseCategories.forEach(cat => {
            if (cat.id == 1 && cat.name === 'Category 1') return;
            if (cat.id == 2 && (cat.name || '').includes('AMC Centre')) return;
            if (assignedCatIds !== null && !assignedCatIds.has(String(cat.id))) return;
            html += `<option value="${esc(String(cat.id))}">${esc(cat.name)}</option>`;
        });
        filterSelect.innerHTML = html;
        if (filterSelect.querySelector(`option[value="${CSS.escape ? CSS.escape(currentVal) : currentVal}"]`)) {
            filterSelect.value = currentVal;
        } else {
            filterSelect.value = 'all';
            appliedCoursesFilter = 'all';
        }
    }

    // 2 & 3. Update Add & Edit Course Modal Category Selects (#add-course-category, #edit-course-category)
    const courseCatOptions = [];
    courseCategories.forEach(cat => {
        if (cat.id == 1 && cat.name === 'Category 1') return;
        if (cat.id == 2 && (cat.name || '').includes('AMC Centre')) return;
        courseCatOptions.push(`<option value="${cat.id}">${esc(cat.name)}</option>`);
    });
    const catHtml = courseCatOptions.join('');
    ['add-course-category', 'edit-course-category'].forEach(selId => {
        const sel = document.getElementById(selId);
        if (!sel) return;
        const prevVal = sel.value;
        if (catHtml) {
            sel.innerHTML = catHtml;
            if (prevVal && sel.querySelector(`option[value="${CSS.escape ? CSS.escape(prevVal) : prevVal}"]`)) {
                sel.value = prevVal;
            } else if (sel.options.length > 0) {
                sel.selectedIndex = 0;
            }
        }
    });

    // 4. Update Manage Category list inside Add Course Category modal
    renderManageCategoriesList();
}

function renderManageCategoriesList() {
    const listEl = document.getElementById('manage-categories-list');
    if (!listEl) return;

    const visibleCats = (courseCategories || []).filter(cat => {
        if (cat.id == 1 && cat.name === 'Category 1') return false;
        if (cat.id == 2 && (cat.name || '').includes('AMC Centre')) return false;
        return !cat.is_system;
    });

    if (visibleCats.length === 0) {
        listEl.innerHTML = '<div style="padding: 0.65rem 0.25rem; font-size: 0.82rem; color: var(--text-muted); text-align: center;">No categories available</div>';
        return;
    }

    listEl.innerHTML = visibleCats.map(cat => {
        const cid = normId(cat.id);
        const count = parseInt(cat.course_count || 0, 10);
        const safeName = escJs(cat.name || '');
        const hasCourses = count > 0;
        const delStyle = hasCourses
            ? 'width: 30px; height: 30px; padding: 0; display: inline-flex; align-items: center; justify-content: center; background: rgba(239, 68, 68, 0.06); color: #ef4444; border: 1px solid rgba(239, 68, 68, 0.2); border-radius: 6px; cursor: not-allowed; opacity: 0.45; flex: 0 0 auto;'
            : 'width: 30px; height: 30px; padding: 0; display: inline-flex; align-items: center; justify-content: center; background: rgba(239, 68, 68, 0.12); color: #ef4444; border: 1px solid rgba(239, 68, 68, 0.35); border-radius: 6px; cursor: pointer; flex: 0 0 auto;';
        const delTitle = hasCourses
            ? `Cannot delete (${count} course${count === 1 ? '' : 's'} assigned)`
            : 'Delete Category';
        return `
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; padding: 0.45rem 0; border-bottom: 1px solid var(--border-subtle);">
                <div style="display: flex; align-items: center; gap: 0.5rem; min-width: 0;">
                    <span style="font-size: 0.86rem; font-weight: 600; color: var(--text-main); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">${esc(cat.name)}</span>
                    <span style="font-size: 0.72rem; color: var(--text-muted); white-space: nowrap;">(${count} ${count === 1 ? 'course' : 'courses'})</span>
                </div>
                <button type="button" onclick="confirmDeleteCategory('${cid}', '${safeName}', ${count})" title="${esc(delTitle)}" aria-label="Delete ${esc(cat.name)}" style="${delStyle}">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>
                </button>
            </div>
        `;
    }).join('');
}

function confirmDeleteCategory(catId, catName, courseCount) {
    if (parseInt(courseCount || 0, 10) > 0) {
        showToast(`Cannot delete "${catName}" because ${courseCount} course(s) are assigned to it.`, 'warning');
        return;
    }
    const idEl = document.getElementById('delete-category-id');
    const dispEl = document.getElementById('delete-category-name-display');
    if (idEl) idEl.value = String(catId);
    if (dispEl) dispEl.textContent = `"${catName}"`;
    const confirmModal = document.getElementById('modal-delete-category-confirm');
    if (confirmModal) confirmModal.classList.add('visible');
}
window.confirmDeleteCategory = confirmDeleteCategory;

async function submitDeleteCategory() {
    const catId = normId(document.getElementById('delete-category-id')?.value);
    if (!catId) return;

    const btn = document.getElementById('btn-confirm-delete-category');
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Deleting...';
    }
    try {
        const res = await fetch('/api/categories/delete', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ category_id: catId })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast(data.message || 'Category deleted successfully', 'success');
            closeModal('modal-delete-category-confirm');
            await loadCategories();
            await loadCourses();
        } else {
            showToast(data.message || 'Failed to delete category', 'error');
        }
    } catch (err) {
        showToast('Network error while deleting category', 'error');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg><span>Delete</span>';
        }
    }
}
window.submitDeleteCategory = submitDeleteCategory;

function openAddCategoryModal() {
    const nameInput = document.getElementById('add-category-name');
    if (nameInput) nameInput.value = '';
    renderManageCategoriesList();
    const modal = document.getElementById('modal-add-category');
    if (modal) modal.classList.add('visible');
    setTimeout(() => { if (nameInput) nameInput.focus(); }, 100);
}

async function submitAddCategory() {
    const nameInput = document.getElementById('add-category-name');
    const submitBtn = document.getElementById('btn-submit-add-category');

    const name = nameInput ? nameInput.value.trim() : '';

    if (!name) {
        showToast('Please enter a Category Name', 'error');
        if (nameInput) nameInput.focus();
        return;
    }

    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Creating...';
    }

    try {
        const res = await fetch('/api/categories/create', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ name, parent: 2 })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast(`Category "${name}" created successfully`, 'success');
            if (nameInput) nameInput.value = '';
            closeModal('modal-add-category');
            await loadCategories();
            await loadCourses();
        } else {
            showToast(data.message || 'Failed to create category', 'error');
        }
    } catch (err) {
        showToast('Network error while creating category', 'error');
    } finally {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = 'Create Category';
        }
    }
}

// ============================================================
// ACADEMIC YEARS (Account Settings & User Management)
// ============================================================
let academicYears = [];

async function loadAcademicYears() {
    try {
        const res = await fetch('/api/academic-years');
        const data = await res.json();
        if (data.status === 'success' && Array.isArray(data.data)) {
            academicYears = data.data;
            populateAcademicYearDropdowns();
        }
    } catch (e) {
        console.warn('Failed to load academic years:', e);
    }
}

function getAllKnownAcademicYearNames() {
    const seen = new Set();
    const names = [];
    (academicYears || []).forEach(ay => {
        const n = String(ay.name || '').trim();
        if (n && !seen.has(n.toLowerCase())) {
            seen.add(n.toLowerCase());
            names.push(n);
        }
    });
    (allUsers || []).forEach(u => {
        const n = String(u.academic_year || '').trim();
        if (n && !seen.has(n.toLowerCase())) {
            seen.add(n.toLowerCase());
            names.push(n);
        }
    });
    return names.sort((a, b) => a.localeCompare(b));
}

function populateAcademicYearDropdowns() {
    const names = getAllKnownAcademicYearNames();

    const ayOptionsContainer = document.getElementById('users-filter-ay-options');
    if (ayOptionsContainer) {
        const checkedVals = new Set(
            Array.from(ayOptionsContainer.querySelectorAll('.users-filter-chk-ay:checked')).map(cb => cb.value)
        );
        usersFilterAcademicYears.forEach(yr => checkedVals.add(yr));

        if (names.length === 0) {
            ayOptionsContainer.innerHTML = '<div style="padding: 0.35rem 0.9rem; font-size: 0.8rem; color: var(--text-muted);">No academic years</div>';
        } else {
            ayOptionsContainer.innerHTML = names.map(yr => {
                const isChecked = (checkedVals.has(yr) || usersFilterAcademicYears.has(yr.toLowerCase())) ? 'checked' : '';
                return `
                    <label class="multi-filter-option">
                        <input type="checkbox" class="users-filter-chk-ay" value="${esc(yr)}" ${isChecked} onchange="onUsersFilterCheckboxChange()">
                        <span>${esc(yr)}</span>
                    </label>
                `;
            }).join('');
        }
        if (typeof updateUsersUnifiedFilterLabel === 'function') {
            updateUsersUnifiedFilterLabel();
        }
    }

    const formSel = document.getElementById('user-form-academic-year');
    if (formSel) {
        const prevVal = formSel.value || '';
        let html = '<option value="">Select Academic Year...</option>';
        names.forEach(yr => {
            html += `<option value="${esc(yr)}">${esc(yr)}</option>`;
        });
        formSel.innerHTML = html;
        if (prevVal && Array.from(formSel.options).some(opt => opt.value === prevVal)) {
            formSel.value = prevVal;
        }
    }

    renderManageAcademicYearsList();
}

function renderManageAcademicYearsList() {
    const listEl = document.getElementById('manage-academic-years-list');
    if (!listEl) return;

    const list = academicYears || [];
    if (list.length === 0) {
        listEl.innerHTML = '<div style="padding: 0.65rem 0.25rem; font-size: 0.82rem; color: var(--text-muted); text-align: center;">No academic years available</div>';
        return;
    }

    listEl.innerHTML = list.map(ay => {
        const aid = normId(ay.id);
        const count = parseInt(ay.user_count || 0, 10);
        const safeName = escJs(ay.name || '');
        const hasUsers = count > 0;
        const delStyle = hasUsers
            ? 'width: 30px; height: 30px; padding: 0; display: inline-flex; align-items: center; justify-content: center; background: rgba(239, 68, 68, 0.06); color: #ef4444; border: 1px solid rgba(239, 68, 68, 0.2); border-radius: 6px; cursor: not-allowed; opacity: 0.45; flex: 0 0 auto;'
            : 'width: 30px; height: 30px; padding: 0; display: inline-flex; align-items: center; justify-content: center; background: rgba(239, 68, 68, 0.12); color: #ef4444; border: 1px solid rgba(239, 68, 68, 0.35); border-radius: 6px; cursor: pointer; flex: 0 0 auto;';
        const delTitle = hasUsers
            ? `Cannot delete (${count} user${count === 1 ? '' : 's'} assigned)`
            : 'Delete Academic Year';
        return `
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; padding: 0.45rem 0; border-bottom: 1px solid var(--border-subtle);">
                <div style="display: flex; align-items: center; gap: 0.5rem; min-width: 0;">
                    <span style="font-size: 0.86rem; font-weight: 600; color: var(--text-main); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">${esc(ay.name)}</span>
                    <span style="font-size: 0.72rem; color: var(--text-muted); white-space: nowrap;">(${count} ${count === 1 ? 'user' : 'users'})</span>
                </div>
                <button type="button" onclick="confirmDeleteAcademicYear('${aid}', '${safeName}', ${count})" title="${esc(delTitle)}" aria-label="Delete ${esc(ay.name)}" style="${delStyle}">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>
                </button>
            </div>
        `;
    }).join('');
}

function confirmDeleteAcademicYear(ayId, ayName, userCount) {
    if (parseInt(userCount || 0, 10) > 0) {
        showToast(`Cannot delete "${ayName}" because ${userCount} user(s) are assigned to it.`, 'warning');
        return;
    }
    const idEl = document.getElementById('delete-academic-year-id');
    const dispEl = document.getElementById('delete-academic-year-name-display');
    if (idEl) idEl.value = String(ayId);
    if (dispEl) dispEl.textContent = `"${ayName}"`;
    const confirmModal = document.getElementById('modal-delete-academic-year-confirm');
    if (confirmModal) confirmModal.classList.add('visible');
}
window.confirmDeleteAcademicYear = confirmDeleteAcademicYear;

async function submitDeleteAcademicYear() {
    const ayId = normId(document.getElementById('delete-academic-year-id')?.value);
    if (!ayId) return;

    const btn = document.getElementById('btn-confirm-delete-academic-year');
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Deleting...';
    }
    try {
        const res = await fetch('/api/academic-years/delete', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ academic_year_id: ayId })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast(data.message || 'Academic Year deleted successfully', 'success');
            closeModal('modal-delete-academic-year-confirm');
            await loadAcademicYears();
        } else {
            showToast(data.message || 'Failed to delete Academic Year', 'error');
        }
    } catch (err) {
        showToast('Network error while deleting Academic Year', 'error');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg><span>Delete</span>';
        }
    }
}
window.submitDeleteAcademicYear = submitDeleteAcademicYear;

async function openAddAcademicYearModal() {
    const nameInput = document.getElementById('add-academic-year-name');
    if (nameInput) nameInput.value = '';
    await loadAcademicYears();
    const modal = document.getElementById('modal-add-academic-year');
    if (modal) modal.classList.add('visible');
    setTimeout(() => { if (nameInput) nameInput.focus(); }, 100);
}
window.openAddAcademicYearModal = openAddAcademicYearModal;

async function submitAddAcademicYear() {
    const nameInput = document.getElementById('add-academic-year-name');
    const submitBtn = document.getElementById('btn-submit-add-academic-year');
    const name = nameInput ? nameInput.value.trim() : '';

    if (!name) {
        showToast('Please enter an Academic Year', 'error');
        if (nameInput) nameInput.focus();
        return;
    }

    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Creating...';
    }

    try {
        const res = await fetch('/api/academic-years/create', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ name })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast(`Academic Year "${name}" created successfully`, 'success');
            if (nameInput) nameInput.value = '';
            closeModal('modal-add-academic-year');
            await loadAcademicYears();
        } else {
            showToast(data.message || 'Failed to create Academic Year', 'error');
        }
    } catch (err) {
        showToast('Network error while creating Academic Year', 'error');
    } finally {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = 'Create Academic Year';
        }
    }
}
window.submitAddAcademicYear = submitAddAcademicYear;

async function loadCourses() {
    try {
        await loadCategories();
        const res = await fetch('/api/courses');
        const data = await res.json();
        if (data.status === 'success') {
            courses = data.data;
            populateCategoryDropdowns();
            renderDashboardMockupGrid();
            renderCourses(appliedCoursesFilter || 'all');
        }
    } catch (e) {
        console.warn('Failed to load courses:', e);
    }
}

let dashboardCoursesCurrentPage = 1;
const dashboardCoursesPageSize = 20;

function changeDashboardCoursesPage(newPage) {
    dashboardCoursesCurrentPage = newPage;
    renderDashboardMockupGrid();
}
window.changeDashboardCoursesPage = changeDashboardCoursesPage;

function renderDashboardMockupGrid() {
    const grid = document.getElementById('dashboard-courses-grid');
    const paginationContainer = document.getElementById('dashboard-pagination-container');
    if (!grid) return;
    grid.innerHTML = '';

    const isStudent = currentUser && currentUser.role === 'student';
    const isCourseAdmin = currentUser && currentUser.role === 'courseadmin';
    const countEl = document.getElementById('dashboard-batches-count');

    // Filter courses for student or course admin to their assigned courses
    const userAssignedIds = (isStudent || isCourseAdmin)
        ? ((currentUser.assigned_courses && currentUser.assigned_courses.length > 0)
            ? currentUser.assigned_courses.map(normId)
            : (currentUser.enrolled_courses || []).map(c => normId(c.id)))
        : null;

    const displayCourses = userAssignedIds
        ? courses.filter(c => {
            if (isStudent && Number(c.visible) === 0) return false;
            return userAssignedIds.includes(normId(c.id)) || Boolean(c.can_edit);
        })
        : courses;

    if (countEl) {
        if (isStudent || isCourseAdmin) {
            countEl.textContent = `${displayCourses.length} ASSIGNED ${displayCourses.length === 1 ? 'BATCH' : 'BATCHES'}`;
        } else {
            countEl.textContent = `${displayCourses.length} TOTAL BATCHES REGISTERED`;
        }
    }

    if (displayCourses.length === 0) {
        if (paginationContainer) paginationContainer.innerHTML = '';
        grid.innerHTML = `
            <div style="grid-column: 1 / -1; text-align: center; padding: 3rem 1.5rem; background: var(--bg-card); border: 1px dashed var(--border-subtle); border-radius: 12px; color: var(--text-muted);">
                <div style="font-weight: 600; font-size: 0.95rem; color: var(--text-main); margin-bottom: 0.35rem;">No Active Batches</div>
                <div style="font-size: 0.85rem;">There are no active training batches currently registered in your dashboard.</div>
            </div>
        `;
        return;
    }

    const totalCourses = displayCourses.length;
    const totalPages = Math.max(1, Math.ceil(totalCourses / dashboardCoursesPageSize));
    if (dashboardCoursesCurrentPage > totalPages) dashboardCoursesCurrentPage = totalPages;
    if (dashboardCoursesCurrentPage < 1) dashboardCoursesCurrentPage = 1;

    const startIndex = (dashboardCoursesCurrentPage - 1) * dashboardCoursesPageSize;
    const endIndex = Math.min(startIndex + dashboardCoursesPageSize, totalCourses);
    const pageCourses = displayCourses.slice(startIndex, endIndex);

    pageCourses.forEach((c) => {
        const enrolledCount = c.enrolled_count !== undefined ? c.enrolled_count : 0;
        const educator = {
            name: (c.educator_name && c.educator_name !== 'Directing Staff') ? c.educator_name : 'Not Assigned',
            role: (c.educator_role && c.educator_role !== 'Unassigned') ? c.educator_role : 'Course Admin',
            initials: (c.educator_initials && c.educator_initials !== 'DS') ? c.educator_initials : 'CA'
        };
        const deptName = c.category_name || 'Officers Training College';

        let cadre = 'med';
        const catCode = (c.category_code || '').toUpperCase();
        const catName = (c.category_name || '').toLowerCase();
        const fullName = (c.fullname || '').toLowerCase();

        if (catCode.includes('NUR') || catName.includes('nurs') || fullName.includes('nursing')) {
            cadre = 'nur';
        } else if (catCode.includes('NT') || catName.includes('non-tech') || fullName.includes('non-tech')) {
            cadre = 'nt';
        }

        const courseDisplayTitle = (c.shortname && !c.fullname.toLowerCase().startsWith(c.shortname.toLowerCase()))
            ? `${c.shortname} - ${c.fullname}`
            : c.fullname;

        const card = document.createElement('div');
        card.className = `mockup-course-card cadre-${cadre}`;
        card.innerHTML = `
            <div class="mockup-card-accent-bar"></div>

            <div class="mockup-card-title-section">
                <h3 class="mockup-card-title" title="${esc(courseDisplayTitle)}">${esc(courseDisplayTitle)}</h3>
                <div class="mockup-meta-row">
                    <span class="mockup-meta-item">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg>
                        ${esc(deptName)}
                    </span>
                </div>
            </div>

            <div class="mockup-stat-boxes">
                <div class="mockup-stat-col">
                    <div class="mockup-stat-lbl">
                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                        ENROLLED
                    </div>
                    <div class="mockup-stat-val-group">
                        <span class="mockup-stat-val-num">${enrolledCount}</span>
                        <span class="mockup-stat-val-text">${enrolledCount === 1 ? 'OFFICER' : 'OFFICERS'}</span>
                    </div>
                </div>
                <div class="mockup-stat-col mockup-educator-col">
                    <div class="mockup-stat-lbl">
                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                        COURSE ADMIN
                    </div>
                    <div class="mockup-educator-wrap">
                        <div class="mockup-avatar-badge cadre-${cadre}">${esc(educator.initials)}</div>
                        <div class="mockup-educator-info">
                            <div class="mockup-educator-name" title="${esc(educator.name)}">${esc(educator.name)}</div>
                            <div class="mockup-educator-role">${esc(educator.role)}</div>
                        </div>
                    </div>
                </div>
            </div>

            ${(currentUser && (currentUser.role === 'instituteadmin' || currentUser.role === 'courseadmin')) ? `
            <button type="button" class="btn-mockup-console cadre-${cadre}" onclick="openCourseEnrolledModal('${c.id}')">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                <span>Enrolled</span>
            </button>
            ` : ''}
        `;
        grid.appendChild(card);
    });

    if (paginationContainer) {
        paginationContainer.innerHTML = buildPaginationBarHtml({
            currentPage: dashboardCoursesCurrentPage,
            totalItems: totalCourses,
            pageSize: dashboardCoursesPageSize,
            itemSingular: 'course',
            itemPlural: 'courses',
            onPageChangeFn: 'changeDashboardCoursesPage',
            barClass: 'dashboard-pagination-bar',
            barStyle: 'display: flex; justify-content: space-between; align-items: center; margin-top: 1.25rem; padding: 0.75rem 1rem; background: var(--bg-card); border: 1px solid var(--border-subtle); border-radius: 10px; flex-wrap: wrap; gap: 0.75rem;'
        });
    }
}

let activeEnrolledCourseId = 0;
let activeEnrolledCourseDisplayTitle = '';
let activeEnrolledCourseShortname = '';
let activeEnrolledCourseCanEdit = false;
let activeEnrolledList = [];
let activeEnrolledAvailableStudents = [];
let selectedCourseStudentFile = null;

async function openCourseEnrolledModal(courseId) {
    const modal = document.getElementById('modal-course-enrolled');
    const titleEl = document.getElementById('modal-course-enrolled-title');
    const tbody = document.getElementById('course-enrolled-table-body');
    const addBtn = document.getElementById('btn-open-add-course-student');
    const actionTh = document.getElementById('course-enrolled-action-th');
    if (!modal || !tbody) return;

    activeEnrolledCourseId = normId(courseId);
    const course = courses.find(c => normId(c.id) === activeEnrolledCourseId);
    activeEnrolledCourseCanEdit = !!(course && course.can_edit) || (currentUser && currentUser.role === 'instituteadmin');
    activeEnrolledCourseShortname = (course && course.shortname) ? course.shortname : `course_${activeEnrolledCourseId}`;
    activeEnrolledCourseDisplayTitle = course
        ? ((course.shortname && !course.fullname.toLowerCase().startsWith(course.shortname.toLowerCase()))
            ? `${course.shortname} - ${course.fullname}`
            : course.fullname)
        : 'Course';

    if (titleEl) {
        const span = titleEl.querySelector('span');
        if (span) span.textContent = 'Enrolled Students';
    }

    if (addBtn) {
        addBtn.style.display = activeEnrolledCourseCanEdit ? 'inline-flex' : 'none';
    }
    if (actionTh) {
        actionTh.style.display = activeEnrolledCourseCanEdit ? '' : 'none';
    }

    const colSpan = activeEnrolledCourseCanEdit ? 5 : 4;
    tbody.innerHTML = `<tr><td colspan="${colSpan}" style="text-align: center; padding: 1.5rem; color: var(--text-muted);">Loading enrolled students...</td></tr>`;
    modal.classList.add('visible');

    await refreshCourseEnrolledModal();
}
window.openCourseEnrolledModal = openCourseEnrolledModal;

async function refreshCourseEnrolledModal() {
    const tbody = document.getElementById('course-enrolled-table-body');
    if (!tbody || !activeEnrolledCourseId) return;

    const colSpan = activeEnrolledCourseCanEdit ? 5 : 4;
    try {
        const res = await fetch(`/api/course-enrolled?course_id=${encodeURIComponent(activeEnrolledCourseId)}`);
        const json = await res.json();
        if (json.status !== 'success') {
            tbody.innerHTML = `<tr><td colspan="${colSpan}" style="text-align: center; padding: 1.5rem; color: #f87171;">${esc(json.message || 'Failed to load enrolled students')}</td></tr>`;
            return;
        }
        const list = Array.isArray(json.data) ? json.data : [];
        activeEnrolledList = list;
        activeEnrolledAvailableStudents = Array.isArray(json.available_students) ? json.available_students : [];

        if (list.length === 0) {
            tbody.innerHTML = `<tr><td colspan="${colSpan}" style="text-align: center; padding: 1.5rem; color: var(--text-muted);">No students assigned to this course yet.</td></tr>`;
            return;
        }
        tbody.innerHTML = list.map(u => {
            const fullName = `${u.firstname || ''} ${u.lastname || ''}`.trim();
            const statusHtml = u.suspended == 1
                ? `<span class="badge-status-suspended"><span style="display:inline-block; width:6px; height:6px; border-radius:50%; background:#ef4444;"></span>Deactive</span>`
                : `<span class="badge-status-active"><span style="display:inline-block; width:6px; height:6px; border-radius:50%; background:#22c55e;"></span>Active</span>`;
            const actionCell = activeEnrolledCourseCanEdit ? `
                <td style="text-align: right;">
                    <button type="button" class="btn-card danger btn-table-action" style="width: 32px; height: 32px; padding: 0; display: inline-flex; align-items: center; justify-content: center;" title="Delete Student from Course" aria-label="Delete Student" onclick="confirmRemoveCourseStudent('${u.id}', '${esc(u.username)}', '${esc(fullName)}')">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>
                    </button>
                </td>` : '';
            return `
                <tr>
                    <td><code>${esc(u.username)}</code></td>
                    <td style="font-weight: 600;">${esc(fullName)}</td>
                    <td>${esc(u.email || '-')}</td>
                    <td>${statusHtml}</td>
                    ${actionCell}
                </tr>
            `;
        }).join('');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="${colSpan}" style="text-align: center; padding: 1.5rem; color: #f87171;">Error loading enrolled students: ${esc(e.message)}</td></tr>`;
    }
}

function filterCourseAddStudents(query = '') {
    const selectEl = document.getElementById('course-add-student-select');
    const resultsEl = document.getElementById('course-add-student-search-results');
    if (!selectEl) return;

    const q = String(query || '').trim().toLowerCase().replace(/\s+/g, ' ');
    const tokens = q ? q.split(' ').filter(Boolean) : [];
    const matches = tokens.length > 0
        ? activeEnrolledAvailableStudents.filter(s => {
            const uname = String(s.username || '').trim().toLowerCase();
            const fullName = `${s.firstname || ''} ${s.lastname || ''}`.trim().toLowerCase().replace(/\s+/g, ' ');
            const email = String(s.email || '').trim().toLowerCase();
            const haystack = `${uname} ${fullName} ${email}`;
            return tokens.every(tok => haystack.includes(tok));
        })
        : activeEnrolledAvailableStudents;

    if (matches.length === 0) {
        selectEl.innerHTML = '<option value="">-- No matching student found --</option>';
        selectEl.value = '';
        if (resultsEl) {
            if (q) {
                resultsEl.style.display = 'block';
                resultsEl.innerHTML = '<div style="padding: 0.55rem 0.75rem; font-size: 0.8rem; color: var(--text-muted);">No matching students found.</div>';
            } else {
                resultsEl.style.display = 'none';
                resultsEl.innerHTML = '';
            }
        }
        return;
    }

    let optionsHtml = q
        ? `<option value="">-- ${matches.length} matching student${matches.length === 1 ? '' : 's'} --</option>`
        : '<option value="">-- Select Student --</option>';
    matches.forEach(s => {
        const name = `${s.firstname || ''} ${s.lastname || ''}`.trim();
        optionsHtml += `<option value="${s.id}">${esc(s.username)} — ${esc(name)}</option>`;
    });
    selectEl.innerHTML = optionsHtml;

    const exactMatch = q ? matches.find(s => String(s.username || '').toLowerCase() === q) : null;
    if (exactMatch) {
        selectEl.value = String(exactMatch.id);
    } else if (q && matches.length === 1) {
        selectEl.value = String(matches[0].id);
    } else {
        selectEl.value = '';
    }

    if (resultsEl) {
        if (q) {
            resultsEl.style.display = 'block';
            resultsEl.innerHTML = matches.map(s => {
                const name = `${s.firstname || ''} ${s.lastname || ''}`.trim();
                const isSelected = String(selectEl.value) === String(s.id);
                return `<button type="button" onclick="selectCourseAddStudentMatch('${s.id}')" style="width: 100%; text-align: left; padding: 0.5rem 0.75rem; border: none; border-bottom: 1px solid var(--border-subtle); background: ${isSelected ? 'rgba(139, 30, 47, 0.14)' : 'transparent'}; color: var(--text-main); font-size: 0.82rem; cursor: pointer; display: flex; justify-content: space-between; align-items: center; gap: 0.5rem;">
                    <span><strong>${esc(s.username)}</strong> — ${esc(name)}</span>
                </button>`;
            }).join('');
        } else {
            resultsEl.style.display = 'none';
            resultsEl.innerHTML = '';
        }
    }
}
window.filterCourseAddStudents = filterCourseAddStudents;

function selectCourseAddStudentMatch(userId) {
    const selectEl = document.getElementById('course-add-student-select');
    const resultsEl = document.getElementById('course-add-student-search-results');
    if (selectEl) {
        selectEl.value = String(userId);
    }
    if (resultsEl) {
        resultsEl.style.display = 'none';
    }
}
window.selectCourseAddStudentMatch = selectCourseAddStudentMatch;

function handleCourseAddStudentSelectChange(selectEl) {
    const resultsEl = document.getElementById('course-add-student-search-results');
    if (resultsEl && selectEl && selectEl.value) {
        resultsEl.style.display = 'none';
    }
}
window.handleCourseAddStudentSelectChange = handleCourseAddStudentSelectChange;

function openAddCourseStudentModal() {
    if (!activeEnrolledCourseId) return;
    const modal = document.getElementById('modal-add-course-student');
    const courseNameEl = document.getElementById('add-course-student-course-name');
    const searchEl = document.getElementById('course-add-student-search');
    const selectEl = document.getElementById('course-add-student-select');
    const statusBox = document.getElementById('course-add-student-status');
    if (!modal || !selectEl) return;

    if (courseNameEl) {
        courseNameEl.textContent = `Target Course: ${activeEnrolledCourseDisplayTitle}`;
    }

    if (searchEl) searchEl.value = '';
    filterCourseAddStudents('');

    clearCourseStudentFile();
    if (statusBox) {
        statusBox.style.display = 'none';
        statusBox.innerHTML = '';
    }
    modal.classList.add('visible');
}
window.openAddCourseStudentModal = openAddCourseStudentModal;

function handleCourseStudentFileSelect(event) {
    const file = event.target.files && event.target.files[0];
    if (!file) return;
    const ext = file.name.split('.').pop().toLowerCase();
    if (!['csv', 'xlsx', 'xls', 'tsv', 'txt'].includes(ext)) {
        showToast('Please select a valid .csv, .xlsx, or .tsv file', 'error');
        clearCourseStudentFile();
        return;
    }
    selectedCourseStudentFile = file;
    const promptEl = document.getElementById('course-student-file-prompt');
    const infoEl = document.getElementById('course-student-file-info');
    const nameEl = document.getElementById('course-student-file-name');
    if (promptEl) promptEl.style.display = 'none';
    if (infoEl) infoEl.style.display = 'flex';
    if (nameEl) nameEl.textContent = file.name;
}
window.handleCourseStudentFileSelect = handleCourseStudentFileSelect;

function clearCourseStudentFile() {
    selectedCourseStudentFile = null;
    const input = document.getElementById('course-add-student-file');
    if (input) input.value = '';
    const promptEl = document.getElementById('course-student-file-prompt');
    const infoEl = document.getElementById('course-student-file-info');
    if (promptEl) promptEl.style.display = 'block';
    if (infoEl) infoEl.style.display = 'none';
}
window.clearCourseStudentFile = clearCourseStudentFile;

async function triggerXlsxDownload(url, fallbackFilename) {
    try {
        const res = await fetch(url);
        if (!res.ok) {
            let msg = 'Failed to download Excel file';
            try {
                const err = await res.json();
                if (err && err.message) msg = err.message;
            } catch (_) {}
            showToast(msg, 'error');
            return;
        }
        const blob = await res.blob();
        const disp = res.headers.get('Content-Disposition') || '';
        const m = disp.match(/filename="?([^"]+)"?/i);
        const filename = (m && m[1]) ? m[1] : fallbackFilename;

        const blobUrl = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = blobUrl;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(blobUrl);
    } catch (e) {
        showToast('Network error while downloading Excel file', 'error');
    }
}

async function downloadEnrolledStudentsExcel() {
    if (!activeEnrolledCourseId) return;
    if (!activeEnrolledList || activeEnrolledList.length === 0) {
        showToast('No enrolled students to export', 'warning');
        return;
    }
    const safeCode = String(activeEnrolledCourseShortname || 'course').replace(/[^A-Za-z0-9_\-]/g, '_');
    await triggerXlsxDownload(
        `/api/course-enrolled-export?course_id=${encodeURIComponent(activeEnrolledCourseId)}`,
        `enrolled_students_${safeCode}.xlsx`
    );
}
window.downloadEnrolledStudentsExcel = downloadEnrolledStudentsExcel;

async function downloadSampleCourseStudentsExcel() {
    await triggerXlsxDownload('/api/course-enrolled-sample', 'add_students_sample.xlsx');
}
window.downloadSampleCourseStudentsExcel = downloadSampleCourseStudentsExcel;
window.downloadSampleCourseStudentsCsv = downloadSampleCourseStudentsExcel;

async function submitAddCourseStudent() {
    const selectEl = document.getElementById('course-add-student-select');
    const statusBox = document.getElementById('course-add-student-status');
    const submitBtn = document.getElementById('btn-submit-course-add-student');
    const selectedUserId = selectEl ? normId(selectEl.value) : '';

    if (!selectedUserId && !selectedCourseStudentFile) {
        showToast('Please select a student or choose a CSV/Excel file', 'error');
        return;
    }

    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Submitting...';
    }
    if (statusBox) {
        statusBox.style.display = 'none';
        statusBox.innerHTML = '';
    }

    const activeCsrfToken = (typeof csrfToken !== 'undefined' && csrfToken) ? csrfToken : (sessionStorage.getItem('ek_csrf_token') || '');
    const messages = [];
    let hasFatalError = false;

    try {
        if (selectedUserId) {
            const res = await fetch('/api/course-enrolled-add', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': activeCsrfToken
                },
                body: JSON.stringify({
                    course_id: activeEnrolledCourseId,
                    user_id: selectedUserId,
                    csrf_token: activeCsrfToken
                })
            });
            const data = await res.json();
            if (data.status === 'success') {
                messages.push(data.message || 'Student assigned to course');
            } else {
                hasFatalError = true;
                messages.push(data.message || 'Failed to assign selected student');
            }
        }

        if (selectedCourseStudentFile) {
            const formData = new FormData();
            formData.append('course_id', String(activeEnrolledCourseId));
            formData.append('file', selectedCourseStudentFile);
            if (activeCsrfToken) formData.append('csrf_token', activeCsrfToken);

            const res = await fetch('/api/course-enrolled-bulk', {
                method: 'POST',
                headers: activeCsrfToken ? { 'X-CSRF-Token': activeCsrfToken } : {},
                body: formData
            });
            const data = await res.json();
            if (data.status === 'success') {
                messages.push(data.message || 'File import completed');
                const errs = data.data && Array.isArray(data.data.errors) ? data.data.errors : [];
                if (errs.length > 0 && statusBox) {
                    statusBox.className = 'bulk-status-box is-error';
                    statusBox.style.display = 'block';
                    statusBox.innerHTML = `<div style="font-weight:700; margin-bottom:0.25rem;">${esc(data.message)}</div>` +
                        errs.map(e => `<div style="font-size:0.78rem;">• Row ${esc(e.row)}: ${esc(e.error)}</div>`).join('');
                    hasFatalError = true; // Keep popup open so admin can review rejected/not-found rows
                }
            } else {
                hasFatalError = true;
                const errs = data.data && Array.isArray(data.data.errors) ? data.data.errors : [];
                if (statusBox) {
                    statusBox.className = 'bulk-status-box is-error';
                    statusBox.style.display = 'block';
                    statusBox.innerHTML = `<div style="font-weight:700; margin-bottom:${errs.length ? '0.25rem' : '0'};">${esc(data.message || 'Bulk import failed')}</div>` +
                        errs.map(e => `<div style="font-size:0.78rem;">• Row ${esc(e.row)}: ${esc(e.error)}</div>`).join('');
                }
                messages.push(errs.length > 0 ? errs[0].error : (data.message || 'Bulk import failed'));
            }
        }

        await refreshCourseEnrolledModal();
        await loadCourses();
        if (currentUser && currentUser.role === 'instituteadmin' && typeof loadUsers === 'function') {
            loadUsers();
        }

        if (!hasFatalError) {
            showToast(messages.join(' • ') || 'Students assigned successfully', 'success');
            closeModal('modal-add-course-student');
        } else if (messages.length > 0) {
            showToast(messages[0], 'warning');
        }
    } catch (e) {
        showToast('Connection error: ' + e.message, 'error');
    } finally {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = 'Submit';
        }
    }
}
window.submitAddCourseStudent = submitAddCourseStudent;

function confirmRemoveCourseStudent(userId, username, fullName) {
    document.getElementById('remove-course-student-userid').value = userId;
    document.getElementById('remove-course-student-display').textContent = fullName ? `${fullName} (${username})` : username;
    document.getElementById('modal-remove-course-student-confirm').classList.add('visible');
}
window.confirmRemoveCourseStudent = confirmRemoveCourseStudent;

async function submitRemoveCourseStudent() {
    const userId = normId(document.getElementById('remove-course-student-userid').value);
    if (!userId || !activeEnrolledCourseId) return;

    const btn = document.getElementById('btn-confirm-remove-course-student');
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Removing...';
    }
    const activeCsrfToken = (typeof csrfToken !== 'undefined' && csrfToken) ? csrfToken : (sessionStorage.getItem('ek_csrf_token') || '');
    try {
        const res = await fetch('/api/course-enrolled-remove', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': activeCsrfToken
            },
            body: JSON.stringify({
                course_id: activeEnrolledCourseId,
                user_id: userId,
                csrf_token: activeCsrfToken
            })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast(data.message || 'Student removed from course', 'success');
            closeModal('modal-remove-course-student-confirm');
            await refreshCourseEnrolledModal();
            await loadCourses();
            if (currentUser && currentUser.role === 'instituteadmin' && typeof loadUsers === 'function') {
                loadUsers();
            }
        } else {
            showToast(data.message || 'Failed to remove student', 'error');
        }
    } catch (e) {
        showToast('Connection error: ' + e.message, 'error');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.textContent = 'Remove';
        }
    }
}
window.submitRemoveCourseStudent = submitRemoveCourseStudent;

let coursesCurrentPage = 1;
const coursesPageSize = 20;

function changeCoursesPage(newPage) {
    coursesCurrentPage = newPage;
    renderCourses(appliedCoursesFilter || 'all');
}
window.changeCoursesPage = changeCoursesPage;

function renderCourses(filter) {
    const grid = document.getElementById('courses-grid');
    const paginationContainer = document.getElementById('courses-pagination-container');
    if (!grid) return;
    grid.innerHTML = '';

    const isStudent = currentUser && currentUser.role === 'student';
    const isCourseAdmin = currentUser && currentUser.role === 'courseadmin';
    const userAssignedIds = (isStudent || isCourseAdmin)
        ? ((currentUser.assigned_courses && currentUser.assigned_courses.length > 0)
            ? currentUser.assigned_courses.map(normId)
            : (isStudent ? (currentUser.enrolled_courses || []).map(c => normId(c.id)) : []))
        : null;

    const filtered = courses.filter(c => {
        if (isStudent && Number(c.visible) === 0) {
            return false;
        }
        if (userAssignedIds && !userAssignedIds.includes(normId(c.id)) && !c.can_edit) {
            return false;
        }
        if (filter === 'all') return true;
        if (filter === 'med') return (c.category_code || '').includes('MED') || (c.category_name || '').toLowerCase().includes('medical');
        if (filter === 'nur') return (c.category_code || '').includes('NUR') || (c.category_name || '').toLowerCase().includes('nursing');
        if (filter === 'nt') return (c.category_code || '').includes('NT') || (c.category_name || '').toLowerCase().includes('non-technical');
        if (String(c.category) === String(filter) || String(c.category_id) === String(filter) || (c.category_code && c.category_code.toLowerCase() === String(filter).toLowerCase())) return true;
        return false;
    });

    if (filtered.length === 0) {
        if (paginationContainer) paginationContainer.innerHTML = '';
        grid.innerHTML = `
            <div style="grid-column: 1 / -1; text-align: center; padding: 3.5rem 1.5rem; background: var(--bg-card); border: 1px dashed var(--border-subtle); border-radius: 12px; color: var(--text-muted);">
                <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" style="margin-bottom: 0.75rem; opacity: 0.5;"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>
                <div style="font-weight: 700; font-size: 1.05rem; color: var(--text-main); margin-bottom: 0.4rem;">
                    ${isStudent ? 'No Assigned Courses' : 'No Courses Available'}
                </div>
                <div style="font-size: 0.88rem; max-width: 420px; margin: 0 auto; line-height: 1.5;">
                    ${isStudent
                        ? 'You have not been assigned to any courses in this category. Please contact your Institute Administrator.'
                        : 'No courses match the selected category filter.'}
                </div>
            </div>
        `;
        return;
    }

    if (currentCoursesViewMode === 'list') {
        grid.classList.add('courses-list-mode');
    } else {
        grid.classList.remove('courses-list-mode');
    }

    const totalCourses = filtered.length;
    const totalPages = Math.max(1, Math.ceil(totalCourses / coursesPageSize));
    if (coursesCurrentPage > totalPages) coursesCurrentPage = totalPages;
    if (coursesCurrentPage < 1) coursesCurrentPage = 1;

    const startIndex = (coursesCurrentPage - 1) * coursesPageSize;
    const endIndex = Math.min(startIndex + coursesPageSize, totalCourses);
    const pageCourses = filtered.slice(startIndex, endIndex);

    pageCourses.forEach(c => {
        let typeClass = 'med';
        if ((c.category_code || '').includes('NUR')) typeClass = 'nur';
        if ((c.category_code || '').includes('NT')) typeClass = 'nt';

        const canEdit = !!(currentUser && currentUser.role === 'instituteadmin' && c.can_edit);
        const openBtnLabel = (currentUser && currentUser.role === 'student') ? 'View Course' : 'Open Course';
        const openIconSvg = `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"></path><path d="M22 3h-6a4 4 0 0 1-4 4v14a3 3 0 0 1 3-3h7z"></path></svg>`;
        const editIconSvg = `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>`;

        // Format course name as "[Course Code] - [Course Name]" (e.g. "MOBC - Medical Basic Course")
        const courseDisplayTitle = (c.shortname && !c.fullname.toLowerCase().startsWith(c.shortname.toLowerCase()))
            ? `${c.shortname} - ${c.fullname}`
            : c.fullname;
        const courseSummary = (c.summary || '').trim();
        const summaryMetaHtml = courseSummary
            ? `<div class="course-meta"${currentCoursesViewMode === 'list' ? ' style="margin-bottom: 0;"' : ''}><span>${esc(courseSummary)}</span></div>`
            : '';

        // Active (Green) or Deactive (Red) status indicator
        const isActive = (c.visible === undefined || parseInt(c.visible) === 1);
        const statusClass = isActive ? 'status-active' : 'status-deactive';

        const card = document.createElement('div');
        card.className = `course-card ${typeClass} ${statusClass}`;

        if (currentCoursesViewMode === 'list') {
            card.innerHTML = `
                <div class="course-card-main-info">
                    <div class="course-header" style="justify-content: flex-start; margin-bottom: 0.2rem;">
                        <span class="course-category-tag" style="margin-left: 0;">${esc(c.category_name || '')}</span>
                    </div>
                    <h3 class="course-title" style="margin-bottom: ${courseSummary ? '0.25rem' : '0'};">${esc(courseDisplayTitle)}</h3>
                    ${summaryMetaHtml}
                </div>
                <div class="course-progress-section" style="padding-top: 0; margin-top: 0; border-top: none;">
                    <div class="card-actions">
                        <button class="btn-card primary" onclick="openClassroom('${c.id}')" title="${openBtnLabel}">
                            ${openIconSvg}
                            <span>${openBtnLabel}</span>
                        </button>
                        ${canEdit ? `
                        <button class="btn-card" onclick="openEditCourseModal('${c.id}')" title="Edit Course Details">
                            ${editIconSvg}
                            <span>Edit</span>
                        </button>` : ''}
                    </div>
                </div>
            `;
        } else {
            card.innerHTML = `
                <div class="course-header" style="justify-content: flex-end;">
                    <span class="course-category-tag">${esc(c.category_name || '')}</span>
                </div>
                <h3 class="course-title">${esc(courseDisplayTitle)}</h3>
                ${summaryMetaHtml}
                <div class="course-progress-section">
                    <div class="card-actions">
                        <button class="btn-card primary" onclick="openClassroom('${c.id}')" title="${openBtnLabel}">
                            ${openIconSvg}
                            <span>${openBtnLabel}</span>
                        </button>
                        ${canEdit ? `
                        <button class="btn-card" onclick="openEditCourseModal('${c.id}')" title="Edit Course Details">
                            ${editIconSvg}
                            <span>Edit</span>
                        </button>` : ''}
                    </div>
                </div>
            `;
        }
        grid.appendChild(card);
    });

    if (paginationContainer) {
        paginationContainer.innerHTML = buildPaginationBarHtml({
            currentPage: coursesCurrentPage,
            totalItems: totalCourses,
            pageSize: coursesPageSize,
            itemSingular: 'course',
            itemPlural: 'courses',
            onPageChangeFn: 'changeCoursesPage',
            barClass: 'courses-pagination-bar',
            barStyle: 'display: flex; justify-content: space-between; align-items: center; margin-top: 1.25rem; padding: 0.75rem 1rem; background: var(--bg-card); border: 1px solid var(--border-subtle); border-radius: 10px; flex-wrap: wrap; gap: 0.75rem;'
        });
    }
}

// ============================================================
// CLASSROOM
// ============================================================
async function openClassroom(courseId) {
    activeCourseId = normId(courseId);
    selectedChapterIds.clear();
    classroomSortField = null;
    classroomSortDir = 'asc';
    classroomChaptersCurrentPage = 1;
    switchTab('classroom');

    // Hide video player so classroom starts cleanly in PPT list mode
    closeClassroomVideo();

    let course = courses.find(c => normId(c.id) === activeCourseId);
    if (!course && currentUser && currentUser.enrolled_courses) {
        course = currentUser.enrolled_courses.find(c => normId(c.id) === activeCourseId);
    }
    if (course) {
        const courseDisplayName = course.shortname + ' - ' + course.fullname;
        const cardHeaderTitle = document.getElementById('classroom-card-header-title');
        if (cardHeaderTitle) cardHeaderTitle.textContent = courseDisplayName;
        const sideEl = document.getElementById('sidebar-course-name');
        if (sideEl) sideEl.textContent = course.fullname;
        const pptSub = document.getElementById('classroom-ppt-subhead');
        if (pptSub) {
            pptSub.textContent = `Tactical instructional slide decks and presentations for ${course.fullname}`;
        }
    }

    // Role-based upload button visibility for this specific course
    const canUpload = (currentUser && currentUser.role === 'instituteadmin') ||
        (currentUser && currentUser.role === 'courseadmin' && (
            (currentUser.assigned_courses || []).map(normId).includes(normId(activeCourseId)) ||
            Boolean(course && course.can_edit)
        ));

    const addPptInline = document.getElementById('classroom-add-ppt-inline-wrapper');
    if (addPptInline) addPptInline.style.display = canUpload ? 'flex' : 'none';
    updateClassroomDeleteButtonState();

    // Load presentations and populate sidebar playlist for this specific course
    loadCoursePpts(activeCourseId);
}

function renderClassroomPlaylist(ppts) {
    const list = document.getElementById('classroom-section-list');
    if (!list) return;
    list.innerHTML = '';

    const titleEl = document.getElementById('classroom-sidebar-title');
    if (titleEl) {
        titleEl.textContent = 'Course Playlist & Chapters';
    }

    if (!ppts || ppts.length === 0) {
        list.innerHTML = `
            <li style="padding: 1.5rem 1rem; text-align: center; color: var(--text-muted); font-size: 0.85rem; line-height: 1.5;">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" style="color: var(--text-dim); margin-bottom: 0.5rem; display: block; margin: 0 auto 0.5rem auto;"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect><line x1="8" y1="21" x2="16" y2="21"></line><line x1="12" y1="17" x2="12" y2="21"></line></svg>
                No presentations or lecture chapters uploaded for this course yet.
            </li>
        `;
        return;
    }

    ppts.forEach((ppt, idx) => {
        const isPlayingThis = (activePlayingPptId === normId(ppt.id));
        const safeTitle = escJs(ppt.title);

        const item = document.createElement('li');
        item.className = 'module-item yt-playlist-item' + (isPlayingThis ? ' active playing' : '');
        item.setAttribute('data-ppt-id', ppt.id);
        item.setAttribute('title', `Play "${esc(ppt.title)}"`);
        item.onclick = () => {
            playPptVideo(ppt.id, safeTitle);
        };

        const iconCol = isPlayingThis 
            ? `<div class="yt-play-icon" style="color: var(--amc-crimson); display: flex; align-items: center; justify-content: center; width: 24px; height: 24px; flex-shrink: 0; background: rgba(136, 0, 21, 0.2); border-radius: 4px;"><svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg></div>`
            : `<div class="yt-item-index" style="width: 24px; height: 24px; border-radius: 4px; background: rgba(255,255,255,0.06); color: var(--text-muted); font-size: 0.76rem; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">${idx + 1}</div>`;

        item.innerHTML = `
            ${iconCol}
            <div class="module-info" style="flex: 1; min-width: 0; overflow: hidden;">
                <div style="display: flex; align-items: center; gap: 0.4rem; justify-content: space-between; overflow: hidden; width: 100%;">
                    <span class="module-name" style="font-weight: 600; font-size: 0.88rem; color: var(--text-main); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; flex: 1; min-width: 0;">${esc(ppt.title)}</span>
                    ${isPlayingThis ? '<span style="font-size: 0.64rem; font-weight: 700; color: var(--amc-crimson); text-transform: uppercase; letter-spacing: 0.5px; flex-shrink: 0; background: rgba(136,0,21,0.15); padding: 1px 5px; border-radius: 3px;">Playing</span>' : ''}
                </div>
            </div>
        `;
        list.appendChild(item);
    });
}
window.renderClassroomPlaylist = renderClassroomPlaylist;

function playNextPlaylistPpt() {
    if (!currentLoadedPpts || currentLoadedPpts.length === 0) return;
    const currentIdx = currentLoadedPpts.findIndex(p => normId(p.id) === activePlayingPptId);
    if (currentIdx !== -1 && currentIdx + 1 < currentLoadedPpts.length) {
        const nextPpt = currentLoadedPpts[currentIdx + 1];
        playPptVideo(nextPpt.id, nextPpt.title);
    }
}
window.playNextPlaylistPpt = playNextPlaylistPpt;

function playPrevPlaylistPpt() {
    if (!currentLoadedPpts || currentLoadedPpts.length === 0) return;
    const currentIdx = currentLoadedPpts.findIndex(p => normId(p.id) === activePlayingPptId);
    if (currentIdx > 0) {
        const prevPpt = currentLoadedPpts[currentIdx - 1];
        playPptVideo(prevPpt.id, prevPpt.title);
    }
}
window.playPrevPlaylistPpt = playPrevPlaylistPpt;

// ============================================================
// APPLICATION & PLAYER LOADER CONTROLLERS
// ============================================================
function showPlayerLoader(text) {
    const overlay = document.getElementById('player-loader-overlay');
    const label = document.getElementById('player-loader-text');
    if (label && text) label.textContent = text;
    if (overlay) overlay.classList.add('active');
}

function hidePlayerLoader() {
    const overlay = document.getElementById('player-loader-overlay');
    if (overlay) overlay.classList.remove('active');
}
window.showPlayerLoader = showPlayerLoader;
window.hidePlayerLoader = hidePlayerLoader;

function showGlobalLoader() {
    const el = document.getElementById('global-top-loader');
    if (el) el.classList.add('active');
}

function hideGlobalLoader() {
    const el = document.getElementById('global-top-loader');
    if (el) el.classList.remove('active');
}
window.showGlobalLoader = showGlobalLoader;
window.hideGlobalLoader = hideGlobalLoader;

// ============================================================
// VIDEO THEATER & PLAYER CONTROLLER
// ============================================================
function playPptVideo(pptId, pptTitle) {
    activePlayingPptId = normId(pptId);
    activePlayingPptTitle = pptTitle || 'Course Presentation';
    updateOfficerWatermark();

    // Show loading animation on video player and top progress bar
    showPlayerLoader(`Loading "${activePlayingPptTitle}"...`);
    showGlobalLoader();

    // Immediately update sidebar playlist to highlight currently playing presentation (YouTube-style)
    renderClassroomPlaylist(currentLoadedPpts);

    // Update section/chapter title in classroom header
    const secTitle = document.getElementById('classroom-section-title');
    if (secTitle) secTitle.textContent = activePlayingPptTitle;

    const topBar = document.getElementById('classroom-top-bar');
    if (topBar) topBar.style.display = 'flex';

    // Find the PPT object from loaded cache
    const ppt = currentLoadedPpts.find(p => normId(p.id) === activePlayingPptId);
    renderTheaterAttachmentBar(ppt);

    // Reveal the video player theater section
    const theaterWrapper = document.getElementById('classroom-video-theater-wrapper');
    if (theaterWrapper) {
        theaterWrapper.style.display = 'block';
        theaterWrapper.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    const backBtn = document.getElementById('classroom-back-to-ppts-btn');
    if (backBtn) backBtn.style.display = 'inline-flex';

    // Hide the PPT Library card below so ONLY the video is visible
    const pptCard = document.getElementById('classroom-ppt-card');
    if (pptCard) {
        pptCard.style.display = 'none';
    }

    // Hide Add presentation button while video is active
    const addPptInline = document.getElementById('classroom-add-ppt-inline-wrapper');
    if (addPptInline) {
        addPptInline.style.display = 'none';
    }

    // Update active video indicators
    const titleEl = document.getElementById('theater-active-ppt-title');
    if (titleEl) titleEl.textContent = activePlayingPptTitle;

    const playStatus = document.getElementById('video-play-status');
    if (playStatus) playStatus.textContent = 'STREAMING: ' + activePlayingPptTitle;

    const subText = document.getElementById('video-sub-text');
    const canvas = document.getElementById('tactical-video-canvas');
    const videoEl = document.getElementById('classroom-html5-video');
    const audioEl = document.getElementById('classroom-html5-audio');

    // Reset previous playback timers and animations
    if (videoPlaybackTimer) {
        clearInterval(videoPlaybackTimer);
        videoPlaybackTimer = null;
    }
    stopTacticalCanvasAnimation();

    if (ppt && ppt.has_media && ppt.media_type === 'video') {
        // Video mode: play real HTML5 video
        activeMediaMode = 'video';
        if (subText) subText.textContent = `Lecture Video • ${esc(ppt.media_filename || 'Video')} • ${esc(ppt.media_file_size_formatted || '720p HD')}`;
        if (canvas) canvas.style.display = 'none';
        if (audioEl) { audioEl.pause(); audioEl.style.display = 'none'; audioEl.removeAttribute('src'); }

        if (videoEl) {
            videoEl.style.display = 'block';
            videoEl.src = ppt.media_stream_url || `/api/course-ppts/${activePlayingPptId}/stream`;
            videoEl.currentTime = 0;
            videoEl.load();
        }
        videoDuration = 1800; // default until loadedmetadata fires
    } else if (ppt && ppt.has_media && ppt.media_type === 'audio') {
        // Audio mode: play real HTML5 audio + tactical audio spectrum canvas
        activeMediaMode = 'audio';
        if (subText) subText.textContent = `Lecture Audio Briefing • ${esc(ppt.media_filename || 'Audio')} • ${esc(ppt.media_file_size_formatted || '')}`;
        if (videoEl) { videoEl.pause(); videoEl.style.display = 'none'; videoEl.removeAttribute('src'); }
        if (canvas) canvas.style.display = 'block';

        if (audioEl) {
            audioEl.src = ppt.media_stream_url || `/api/course-ppts/${activePlayingPptId}/stream`;
            audioEl.currentTime = 0;
            audioEl.load();
        }
        videoDuration = 1800;
    } else {
        // Simulated tactical briefing fallback
        activeMediaMode = 'simulated';
        if (subText) subText.textContent = 'Interactive Tactical Stream • 720p HD • En Subtitles';
        if (videoEl) { videoEl.pause(); videoEl.style.display = 'none'; videoEl.removeAttribute('src'); }
        if (audioEl) { audioEl.pause(); audioEl.style.display = 'none'; audioEl.removeAttribute('src'); }
        if (canvas) canvas.style.display = 'block';
        videoDuration = 1800;
        setTimeout(() => {
            hidePlayerLoader();
            hideGlobalLoader();
        }, 350);
    }

    // Reset video progress to beginning
    videoCurrentTime = 0;
    updateVideoTimeDisplay();

    // Resize canvas if needed
    if (canvas && canvas.parentElement) {
        const rect = canvas.parentElement.getBoundingClientRect();
        if (rect.width > 0 && rect.height > 0) {
            canvas.width = rect.width;
            canvas.height = rect.height;
        }
    }

    // Automatically start playback
    startVideoPlayback();
}

function closeClassroomVideo() {
    pauseVideoPlayback();
    hidePlayerLoader();
    hideGlobalLoader();
    activePlayingPptId = null;
    activePlayingPptTitle = '';
    renderClassroomPlaylist(currentLoadedPpts);

    // Stop and reset HTML5 media elements
    const videoEl = document.getElementById('classroom-html5-video');
    if (videoEl) {
        videoEl.pause();
        videoEl.removeAttribute('src');
        videoEl.load();
        videoEl.style.display = 'none';
    }
    const audioEl = document.getElementById('classroom-html5-audio');
    if (audioEl) {
        audioEl.pause();
        audioEl.removeAttribute('src');
        audioEl.load();
        audioEl.style.display = 'none';
    }
    const canvas = document.getElementById('tactical-video-canvas');
    if (canvas) canvas.style.display = 'block';

    activeMediaMode = 'simulated';

    // Exit fullscreen if currently active
    if (document.fullscreenElement || document.webkitFullscreenElement) {
        if (document.exitFullscreen) {
            document.exitFullscreen().catch(() => {});
        } else if (document.webkitExitFullscreen) {
            document.webkitExitFullscreen();
        }
    }

    const theaterWrapper = document.getElementById('classroom-video-theater-wrapper');
    if (theaterWrapper) {
        theaterWrapper.style.display = 'none';
    }

    const backBtn = document.getElementById('classroom-back-to-ppts-btn');
    if (backBtn) backBtn.style.display = 'none';

    const secTitle = document.getElementById('classroom-section-title');
    if (secTitle) secTitle.textContent = '';

    const topBar = document.getElementById('classroom-top-bar');
    if (topBar) topBar.style.display = 'none';

    // Reveal the PPT Library card below
    const pptCard = document.getElementById('classroom-ppt-card');
    if (pptCard) {
        pptCard.style.display = 'block';
        pptCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    // Restore Add button if authorized
    const canUpload = (currentUser && currentUser.role === 'instituteadmin') ||
        (currentUser && currentUser.role === 'courseadmin' && (currentUser.assigned_courses || []).map(normId).includes(normId(activeCourseId)));
    const addPptInline = document.getElementById('classroom-add-ppt-inline-wrapper');
    if (addPptInline) {
        addPptInline.style.display = canUpload ? 'flex' : 'none';
    }
    const attBar = document.getElementById('classroom-theater-attachment-bar');
    if (attBar) attBar.style.display = 'none';
    updateClassroomDeleteButtonState();

    // Re-render PPT rows to clear playing highlight
    if (currentLoadedPpts && currentLoadedPpts.length > 0) {
        renderCoursePpts(currentLoadedPpts, canUpload);
    }
}

function togglePlayVideo() {
    if (isVideoPlaying) {
        pauseVideoPlayback();
    } else {
        startVideoPlayback();
    }
}

let videoIdleTimer = null;
function resetVideoControlsIdle() {
    const screen = document.getElementById('classroom-video-screen');
    if (!screen) return;
    screen.classList.remove('controls-idle');
    if (videoIdleTimer) clearTimeout(videoIdleTimer);
    if (isVideoPlaying) {
        videoIdleTimer = setTimeout(() => {
            if (isVideoPlaying) {
                screen.classList.add('controls-idle');
            }
        }, 2800);
    }
}

function startVideoPlayback() {
    isVideoPlaying = true;
    const playBtn = document.getElementById('btn-play-pause');
    const playStatus = document.getElementById('video-play-status');
    const bigRing = document.getElementById('play-ring-trigger');

    resetVideoControlsIdle();

    if (playBtn) {
        playBtn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="4" width="4" height="16"></rect><rect x="14" y="4" width="4" height="16"></rect></svg>';
        playBtn.title = 'Pause (Space)';
    }
    if (playStatus) {
        playStatus.textContent = 'STREAMING: ' + (activePlayingPptTitle || 'Tactical Lecture');
    }
    if (bigRing) {
        bigRing.style.opacity = '0';
        bigRing.style.pointerEvents = 'none';
    }

    if (activeMediaMode === 'video') {
        const videoEl = document.getElementById('classroom-html5-video');
        if (videoEl && videoEl.paused) {
            videoEl.play().catch(e => console.warn(e));
        }
    } else if (activeMediaMode === 'audio') {
        const audioEl = document.getElementById('classroom-html5-audio');
        if (audioEl && audioEl.paused) {
            audioEl.play().catch(e => console.warn(e));
        }
        startTacticalCanvasAnimation();
    } else {
        if (videoPlaybackTimer) clearInterval(videoPlaybackTimer);
        videoPlaybackTimer = setInterval(() => {
            if (videoCurrentTime < videoDuration) {
                videoCurrentTime += 1;
                updateVideoTimeDisplay();
            } else {
                pauseVideoPlayback();
            }
        }, 1000);
        startTacticalCanvasAnimation();
    }
}

function pauseVideoPlayback() {
    isVideoPlaying = false;
    const playBtn = document.getElementById('btn-play-pause');
    const playStatus = document.getElementById('video-play-status');
    const bigRing = document.getElementById('play-ring-trigger');
    const screen = document.getElementById('classroom-video-screen');

    if (screen) {
        screen.classList.remove('controls-idle');
    }
    if (videoIdleTimer) clearTimeout(videoIdleTimer);

    if (playBtn) {
        playBtn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>';
        playBtn.title = 'Play (Space)';
    }
    if (playStatus) {
        playStatus.textContent = 'PAUSED: ' + (activePlayingPptTitle || 'Lecture Paused');
    }
    if (bigRing) {
        bigRing.style.opacity = '1';
        bigRing.style.pointerEvents = 'auto';
    }

    if (activeMediaMode === 'video') {
        const videoEl = document.getElementById('classroom-html5-video');
        if (videoEl && !videoEl.paused) {
            videoEl.pause();
        }
    } else if (activeMediaMode === 'audio') {
        const audioEl = document.getElementById('classroom-html5-audio');
        if (audioEl && !audioEl.paused) {
            audioEl.pause();
        }
        stopTacticalCanvasAnimation();
        drawTacticalCanvasFeed(false);
    } else {
        if (videoPlaybackTimer) {
            clearInterval(videoPlaybackTimer);
            videoPlaybackTimer = null;
        }
        stopTacticalCanvasAnimation();
        drawTacticalCanvasFeed(false);
    }
}

function updateVideoTimeDisplay() {
    const timeEl = document.getElementById('video-time-display');
    const progressEl = document.getElementById('timeline-progress');

    const curM = String(Math.floor(videoCurrentTime / 60)).padStart(2, '0');
    const curS = String(videoCurrentTime % 60).padStart(2, '0');
    const durM = String(Math.floor(videoDuration / 60)).padStart(2, '0');
    const durS = String(videoDuration % 60).padStart(2, '0');

    if (timeEl) timeEl.textContent = `${curM}:${curS} / ${durM}:${durS}`;
    if (progressEl) {
        const pct = Math.min(100, Math.max(0, (videoCurrentTime / videoDuration) * 100));
        progressEl.style.width = pct + '%';
    }
}

// Fullscreen API implementation
function toggleFullscreen() {
    const player = document.getElementById('classroom-media-player');
    if (!player) return;

    if (!document.fullscreenElement && !document.webkitFullscreenElement) {
        if (player.requestFullscreen) {
            player.requestFullscreen().catch(err => console.warn(err));
        } else if (player.webkitRequestFullscreen) {
            player.webkitRequestFullscreen();
        }
    } else {
        if (document.exitFullscreen) {
            document.exitFullscreen().catch(err => console.warn(err));
        } else if (document.webkitExitFullscreen) {
            document.webkitExitFullscreen();
        }
    }
}

function handleFullscreenChange() {
    const isFs = !!(document.fullscreenElement || document.webkitFullscreenElement);
    const enterIcon = document.getElementById('icon-fs-enter');
    const exitIcon = document.getElementById('icon-fs-exit');
    const fsBtn = document.getElementById('btn-fullscreen');
    if (enterIcon && exitIcon) {
        enterIcon.style.display = isFs ? 'none' : 'block';
        exitIcon.style.display = isFs ? 'block' : 'none';
    }
    if (fsBtn) {
        fsBtn.title = isFs ? 'Exit Full Screen (Esc / F)' : 'Full Screen (F)';
    }

    // Trigger canvas resize for fullscreen dimensions
    const canvas = document.getElementById('tactical-video-canvas');
    if (canvas && canvas.parentElement) {
        setTimeout(() => {
            const rect = canvas.parentElement.getBoundingClientRect();
            if (rect.width > 0 && rect.height > 0) {
                canvas.width = rect.width;
                canvas.height = rect.height;
                drawTacticalCanvasFeed(isVideoPlaying);
            }
        }, 100);
    }
}

let currentVideoVolume = 1.0;
let previousVideoVolume = 1.0;
let volumeOsdTimer = null;
let volumeActiveTimer = null;

function showVolumeOsd(pct, isMuted) {
    const osd = document.getElementById('yt-volume-osd');
    const osdVal = document.getElementById('yt-volume-osd-val');
    const osdIcon = document.getElementById('yt-volume-osd-icon');
    if (!osd || !osdVal) return;

    osdVal.textContent = isMuted ? 'Muted (0%)' : `${pct}%`;
    if (osdIcon) {
        if (isMuted || pct === 0) {
            osdIcon.innerHTML = `<polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><line x1="23" y1="9" x2="17" y2="15"></line><line x1="17" y1="9" x2="23" y2="15"></line>`;
        } else if (pct < 50) {
            osdIcon.innerHTML = `<polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><path d="M15.54 8.46a5 5 0 0 1 0 7.07"></path>`;
        } else {
            osdIcon.innerHTML = `<polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><path d="M19.07 4.93a10 10 0 0 1 0 14.14M15.54 8.46a5 5 0 0 1 0 7.07"></path>`;
        }
    }

    osd.classList.add('active');
    if (volumeOsdTimer) clearTimeout(volumeOsdTimer);
    volumeOsdTimer = setTimeout(() => {
        osd.classList.remove('active');
    }, 1100);

    // Keep volume control expanded while adjusting
    const volCtrl = document.getElementById('yt-volume-control');
    if (volCtrl) {
        volCtrl.classList.add('active');
        if (volumeActiveTimer) clearTimeout(volumeActiveTimer);
        volumeActiveTimer = setTimeout(() => {
            volCtrl.classList.remove('active');
        }, 1200);
    }
}

function setVideoVolume(vol, triggerOsd = false) {
    vol = Math.max(0, Math.min(1, vol));
    currentVideoVolume = vol;
    const pct = Math.round(vol * 100);

    const videoEl = document.getElementById('classroom-html5-video');
    const audioEl = document.getElementById('classroom-html5-audio');
    const slider = document.getElementById('video-volume-slider');
    const percentEl = document.getElementById('video-volume-percent');
    const volHigh = document.getElementById('icon-vol-high');
    const volLow = document.getElementById('icon-vol-low');
    const volMuted = document.getElementById('icon-vol-muted');
    const volBtn = document.getElementById('btn-volume');

    if (videoEl) {
        videoEl.volume = vol;
        videoEl.muted = (vol === 0);
    }
    if (audioEl) {
        audioEl.volume = vol;
        audioEl.muted = (vol === 0);
    }

    if (slider) {
        slider.value = pct;
        slider.style.background = `linear-gradient(90deg, #ef4444 ${pct}%, rgba(255, 255, 255, 0.3) ${pct}%)`;
        slider.title = `Volume: ${pct}% (Up/Down Arrow)`;
        slider.setAttribute('aria-valuenow', pct);
    }

    if (percentEl) {
        percentEl.textContent = `${pct}%`;
        percentEl.title = `Volume: ${pct}%`;
    }

    if (volHigh && volLow && volMuted) {
        if (vol === 0) {
            volHigh.style.display = 'none';
            volLow.style.display = 'none';
            volMuted.style.display = 'block';
            if (volBtn) volBtn.title = 'Unmute (M) - 0%';
        } else if (vol < 0.5) {
            volHigh.style.display = 'none';
            volLow.style.display = 'block';
            volMuted.style.display = 'none';
            if (volBtn) volBtn.title = `Volume ${pct}% (M to mute)`;
        } else {
            volHigh.style.display = 'block';
            volLow.style.display = 'none';
            volMuted.style.display = 'none';
            if (volBtn) volBtn.title = `Volume ${pct}% (M to mute)`;
        }
    }

    if (triggerOsd) {
        showVolumeOsd(pct, vol === 0);
    }
}

function toggleVideoMute() {
    if (currentVideoVolume > 0) {
        previousVideoVolume = currentVideoVolume;
        setVideoVolume(0, true);
    } else {
        setVideoVolume(previousVideoVolume > 0 ? previousVideoVolume : 1.0, true);
    }
}

// Clean pure black video canvas (YouTube style, no tactical background/equalizer)
function drawTacticalCanvasFeed(isPlaying) {
    const canvas = document.getElementById('tactical-video-canvas');
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    const w = canvas.width;
    const h = canvas.height;
    if (w === 0 || h === 0) return;

    ctx.fillStyle = '#000000';
    ctx.fillRect(0, 0, w, h);
}

function startTacticalCanvasAnimation() {
    stopTacticalCanvasAnimation();
    drawTacticalCanvasFeed(true);
}

function stopTacticalCanvasAnimation() {
    if (videoCanvasAnimId) {
        cancelAnimationFrame(videoCanvasAnimId);
        videoCanvasAnimId = null;
    }
}

function setupVideoPlayerEvents() {
    const scrubber = document.getElementById('timeline-scrubber');
    if (scrubber) {
        scrubber.addEventListener('click', (e) => {
            const rect = scrubber.getBoundingClientRect();
            const pos = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
            videoCurrentTime = Math.floor(pos * videoDuration);
            if (activeMediaMode === 'video') {
                const videoEl = document.getElementById('classroom-html5-video');
                if (videoEl && !isNaN(videoEl.duration)) {
                    videoEl.currentTime = videoCurrentTime;
                }
            } else if (activeMediaMode === 'audio') {
                const audioEl = document.getElementById('classroom-html5-audio');
                if (audioEl && !isNaN(audioEl.duration)) {
                    audioEl.currentTime = videoCurrentTime;
                }
            }
            updateVideoTimeDisplay();
        });
    }

    const playBtn = document.getElementById('btn-play-pause');
    if (playBtn) {
        playBtn.addEventListener('click', togglePlayVideo);
    }

    const volSlider = document.getElementById('video-volume-slider');
    if (volSlider) {
        volSlider.addEventListener('input', (e) => {
            setVideoVolume(parseFloat(e.target.value) / 100);
        });
    }

    const volGroup = document.getElementById('yt-volume-control');
    if (volGroup) {
        volGroup.addEventListener('wheel', (e) => {
            e.preventDefault();
            const step = e.deltaY < 0 ? 0.05 : -0.05;
            setVideoVolume(currentVideoVolume + step, true);
        }, { passive: false });
    }

    const playBig = document.getElementById('play-ring-trigger');
    if (playBig) {
        playBig.addEventListener('click', (e) => {
            e.stopPropagation();
            togglePlayVideo();
        });
    }

    // YouTube-style Seeking & Double Click 10s Skip Gesture
    let seekRippleTimers = { left: null, right: null };
    function showSeekRipple(side) {
        const el = document.getElementById(side === 'right' ? 'yt-seek-ripple-right' : 'yt-seek-ripple-left');
        if (!el) return;
        if (seekRippleTimers[side]) {
            clearTimeout(seekRippleTimers[side]);
        }
        el.classList.remove('active');
        void el.offsetWidth; // trigger reflow
        el.classList.add('active');
        seekRippleTimers[side] = setTimeout(() => {
            el.classList.remove('active');
            seekRippleTimers[side] = null;
        }, 650);
    }

    function seekVideoBy(deltaSeconds) {
        videoCurrentTime = Math.max(0, Math.min(videoDuration, videoCurrentTime + deltaSeconds));
        if (activeMediaMode === 'video') {
            const videoEl = document.getElementById('classroom-html5-video');
            if (videoEl && !isNaN(videoEl.duration)) {
                videoEl.currentTime = videoCurrentTime;
            }
        } else if (activeMediaMode === 'audio') {
            const audioEl = document.getElementById('classroom-html5-audio');
            if (audioEl && !isNaN(audioEl.duration)) {
                audioEl.currentTime = videoCurrentTime;
            }
        }
        updateVideoTimeDisplay();
    }

    let lastScreenClickTime = 0;
    let screenClickTimeout = null;

    function handleVideoScreenClick(e) {
        if (e.target.closest('.custom-controls-bar') || e.target.closest('#play-ring-trigger')) return;

        const screen = document.getElementById('classroom-video-screen');
        if (!screen) return;
        const rect = screen.getBoundingClientRect();
        const clickX = e.clientX - rect.left;
        const isRightSide = clickX > (rect.width / 2);
        const now = Date.now();
        const timeDiff = now - lastScreenClickTime;

        if (timeDiff > 0 && timeDiff < 320) {
            // Double Click detected! Cancel play/pause and seek 10 seconds
            if (screenClickTimeout) {
                clearTimeout(screenClickTimeout);
                screenClickTimeout = null;
            }
            lastScreenClickTime = 0;

            if (isRightSide) {
                seekVideoBy(10);
                showSeekRipple('right');
            } else {
                seekVideoBy(-10);
                showSeekRipple('left');
            }
        } else {
            // First click: queue play/pause toggle
            lastScreenClickTime = now;
            screenClickTimeout = setTimeout(() => {
                togglePlayVideo();
                screenClickTimeout = null;
            }, 260);
        }
    }

    // Bind real HTML5 Video element events
    const videoEl = document.getElementById('classroom-html5-video');
    if (videoEl) {
        videoEl.addEventListener('click', (e) => {
            e.stopPropagation();
            handleVideoScreenClick(e);
        });
        videoEl.addEventListener('loadstart', () => {
            showPlayerLoader('Connecting to stream...');
            showGlobalLoader();
        });
        videoEl.addEventListener('waiting', () => {
            showPlayerLoader('Buffering stream...');
        });
        videoEl.addEventListener('seeking', () => {
            showPlayerLoader('Seeking...');
        });
        videoEl.addEventListener('seeked', () => {
            hidePlayerLoader();
        });
        videoEl.addEventListener('canplay', () => {
            hidePlayerLoader();
            hideGlobalLoader();
        });
        videoEl.addEventListener('playing', () => {
            hidePlayerLoader();
            hideGlobalLoader();
        });
        videoEl.addEventListener('error', () => {
            hidePlayerLoader();
            hideGlobalLoader();
        });
        videoEl.addEventListener('loadedmetadata', () => {
            if (activeMediaMode === 'video' && videoEl.duration && !isNaN(videoEl.duration)) {
                videoDuration = Math.round(videoEl.duration) || 1800;
                updateVideoTimeDisplay();
            }
        });
        videoEl.addEventListener('timeupdate', () => {
            if (activeMediaMode === 'video') {
                videoCurrentTime = Math.round(videoEl.currentTime);
                updateVideoTimeDisplay();
            }
        });
        videoEl.addEventListener('ended', () => {
            if (activeMediaMode === 'video') {
                pauseVideoPlayback();
                // Play next presentation/chapter in playlist like YouTube
                playNextPlaylistPpt();
            }
        });
    }

    // Bind real HTML5 Audio element events
    const audioEl = document.getElementById('classroom-html5-audio');
    if (audioEl) {
        audioEl.addEventListener('loadstart', () => {
            showPlayerLoader('Loading audio stream...');
            showGlobalLoader();
        });
        audioEl.addEventListener('waiting', () => {
            showPlayerLoader('Buffering audio...');
        });
        audioEl.addEventListener('canplay', () => {
            hidePlayerLoader();
            hideGlobalLoader();
        });
        audioEl.addEventListener('playing', () => {
            hidePlayerLoader();
            hideGlobalLoader();
        });
        audioEl.addEventListener('error', () => {
            hidePlayerLoader();
            hideGlobalLoader();
        });
        audioEl.addEventListener('loadedmetadata', () => {
            if (activeMediaMode === 'audio' && audioEl.duration && !isNaN(audioEl.duration)) {
                videoDuration = Math.round(audioEl.duration) || 1800;
                updateVideoTimeDisplay();
            }
        });
        audioEl.addEventListener('timeupdate', () => {
            if (activeMediaMode === 'audio') {
                videoCurrentTime = Math.round(audioEl.currentTime);
                updateVideoTimeDisplay();
            }
        });
        audioEl.addEventListener('ended', () => {
            if (activeMediaMode === 'audio') {
                pauseVideoPlayback();
                // Play next presentation/chapter in playlist like YouTube
                playNextPlaylistPpt();
            }
        });
    }

    const videoScreen = document.getElementById('classroom-video-screen');
    if (videoScreen) {
        videoScreen.addEventListener('click', (e) => {
            handleVideoScreenClick(e);
        });
        videoScreen.addEventListener('mousemove', resetVideoControlsIdle);
        videoScreen.addEventListener('mouseenter', resetVideoControlsIdle);
        videoScreen.addEventListener('mouseleave', () => {
            if (isVideoPlaying) {
                videoScreen.classList.add('controls-idle');
            }
        });
        videoScreen.addEventListener('keydown', (e) => {
            if (e.code === 'Space') {
                e.preventDefault();
                togglePlayVideo();
            } else if (e.code === 'ArrowRight') {
                e.preventDefault();
                seekVideoBy(10);
                showSeekRipple('right');
            } else if (e.code === 'ArrowLeft') {
                e.preventDefault();
                seekVideoBy(-10);
                showSeekRipple('left');
            } else if (e.code === 'ArrowUp') {
                e.preventDefault();
                setVideoVolume(currentVideoVolume + 0.05, true);
            } else if (e.code === 'ArrowDown') {
                e.preventDefault();
                setVideoVolume(currentVideoVolume - 0.05, true);
            } else if (e.code === 'KeyF') {
                e.preventDefault();
                toggleFullscreen();
            } else if (e.code === 'KeyM') {
                e.preventDefault();
                toggleVideoMute();
            } else if (e.code === 'Escape') {
                closeClassroomVideo();
            }
        });
    }

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const theaterWrapper = document.getElementById('classroom-video-theater-wrapper');
            if (theaterWrapper && theaterWrapper.style.display !== 'none' && !document.fullscreenElement && !document.webkitFullscreenElement) {
                closeClassroomVideo();
            }
        }
    });

    document.addEventListener('fullscreenchange', handleFullscreenChange);
    document.addEventListener('webkitfullscreenchange', handleFullscreenChange);

    // Initial canvas dimensions
    const canvas = document.getElementById('tactical-video-canvas');
    if (canvas && canvas.parentElement) {
        const resizeCanvas = () => {
            const rect = canvas.parentElement.getBoundingClientRect();
            if (rect.width > 0 && rect.height > 0) {
                canvas.width = rect.width;
                canvas.height = rect.height;
                drawTacticalCanvasFeed(isVideoPlaying);
            }
        };
        resizeCanvas();
        window.addEventListener('resize', resizeCanvas);
    }
}

// ============================================================
// COURSE PRESENTATIONS / PPT LIBRARY
// ============================================================
async function loadCoursePpts(courseId) {
    const container = document.getElementById('classroom-ppt-container');
    const countBadge = document.getElementById('classroom-ppt-count-badge');
    if (!container) return;

    // Immediately clear stale data and show loading state
    container.innerHTML = `
        <div style="display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 2.5rem 1rem; color: var(--text-muted); font-size: 0.88rem; gap: 0.6rem;">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="spin-icon" style="color: var(--gold-light);"><line x1="12" y1="2" x2="12" y2="6"></line><line x1="12" y1="18" x2="12" y2="22"></line><line x1="4.93" y1="4.93" x2="7.76" y2="7.76"></line><line x1="16.24" y1="16.24" x2="19.07" y2="19.07"></line><line x1="2" y1="12" x2="6" y2="12"></line><line x1="18" y1="12" x2="22" y2="12"></line><line x1="4.93" y1="19.07" x2="7.76" y2="16.24"></line><line x1="16.24" y1="7.76" x2="19.07" y2="4.93"></line></svg>
            <span>Loading course presentations...</span>
        </div>
    `;

    showGlobalLoader();
    try {
        const res = await fetch('/api/course-ppts?course_id=' + courseId);
        const data = await res.json();

        // Prevent race conditions when user switches courses quickly
        if (activeCourseId !== courseId) return;

        if (data.status === 'success') {
            if (data.course) {
                const courseDisplayName = `${data.course.shortname} - ${data.course.fullname}`;
                const cardHeaderTitle = document.getElementById('classroom-card-header-title');
                const sideEl = document.getElementById('sidebar-course-name');
                const pptSub = document.getElementById('classroom-ppt-subhead');
                if (cardHeaderTitle) {
                    cardHeaderTitle.textContent = courseDisplayName;
                }
                if (sideEl && (!sideEl.textContent || sideEl.textContent.includes('Select a course'))) {
                    sideEl.textContent = data.course.fullname;
                }
                if (pptSub) {
                    pptSub.textContent = `Tactical instructional slide decks and presentations for ${data.course.fullname}`;
                }
            }

            currentLoadedPpts = data.data || [];
            classroomChaptersCurrentPage = 1;
            if (countBadge) {
                countBadge.style.display = 'none';
            }
            renderCoursePpts(currentLoadedPpts, data.can_upload);
            renderClassroomPlaylist(currentLoadedPpts);
        } else {
            currentLoadedPpts = [];
            if (countBadge) countBadge.style.display = 'none';
            renderClassroomPlaylist([]);
            container.innerHTML = `
                <div style="padding: 1.5rem; text-align: center; color: #ef4444; background: rgba(239, 68, 68, 0.08); border: 1px solid rgba(239, 68, 68, 0.25); border-radius: 8px; font-size: 0.88rem;">
                    <div style="font-weight: 600; margin-bottom: 0.35rem;">Unable to load presentations</div>
                    <div style="color: var(--text-muted); font-size: 0.82rem; margin-bottom: 0.75rem;">${esc(data.message || 'Server error')}</div>
                    <button class="btn-card" style="padding: 0.35rem 0.85rem; font-size: 0.8rem;" onclick="loadCoursePpts('${courseId}')">Retry</button>
                </div>
            `;
        }
    } catch (e) {
        if (activeCourseId !== courseId) return;
        currentLoadedPpts = [];
        if (countBadge) countBadge.style.display = 'none';
        container.innerHTML = `
            <div style="padding: 1.5rem; text-align: center; color: #ef4444; background: rgba(239, 68, 68, 0.08); border: 1px solid rgba(239, 68, 68, 0.25); border-radius: 8px; font-size: 0.88rem;">
                <div style="font-weight: 600; margin-bottom: 0.35rem;">Connection error</div>
                <div style="color: var(--text-muted); font-size: 0.82rem; margin-bottom: 0.75rem;">Failed to connect to the LMS presentation repository.</div>
                <button class="btn-card" style="padding: 0.35rem 0.85rem; font-size: 0.8rem;" onclick="loadCoursePpts('${courseId}')">Retry</button>
            </div>
        `;
    } finally {
        hideGlobalLoader();
    }
}

let classroomChaptersCurrentPage = 1;
const classroomChaptersPageSize = 20;
let classroomSortField = null; // 'title' | 'modified' | null
let classroomSortDir = 'asc';
const selectedChapterIds = new Set();

function renderTheaterAttachmentBar(ppt) {
    const bar = document.getElementById('classroom-theater-attachment-bar');
    const nameEl = document.getElementById('theater-attached-filename');
    const metaEl = document.getElementById('theater-attached-meta');
    const actionsEl = document.getElementById('theater-attached-actions');
    const viewBtn = document.getElementById('btn-theater-view-file');
    const downloadBtn = document.getElementById('btn-theater-download-file');
    if (!bar || !nameEl || !metaEl || !actionsEl) return;

    const hasFile = !!(
        ppt &&
        ppt.has_file !== false &&
        ppt.has_file !== 0 &&
        ppt.has_file !== '0' &&
        ppt.original_filename &&
        String(ppt.original_filename).trim() !== '' &&
        ppt.original_filename !== '-'
    );
    bar.style.display = 'flex';
    actionsEl.style.display = 'flex';
    if (viewBtn) {
        viewBtn.disabled = !hasFile;
        viewBtn.setAttribute('aria-disabled', String(!hasFile));
        viewBtn.classList.toggle('is-disabled', !hasFile);
        viewBtn.title = hasFile ? 'View attached file' : 'No file attached to this chapter';
    }
    if (downloadBtn) {
        const isStudent = !!(currentUser && currentUser.role === 'student');
        downloadBtn.style.display = isStudent ? 'none' : 'inline-flex';
        downloadBtn.disabled = !hasFile || isStudent;
        downloadBtn.setAttribute('aria-disabled', String(!hasFile || isStudent));
        downloadBtn.classList.toggle('is-disabled', !hasFile || isStudent);
        downloadBtn.title = hasFile ? 'Download attached file' : 'No file attached to this chapter';
    }

    if (hasFile) {
        nameEl.textContent = ppt.original_filename;
        const typeLabel = ppt.file_type || 'FILE';
        const sizeLabel = ppt.file_size_formatted || '';
        metaEl.textContent = sizeLabel ? `${typeLabel} • ${sizeLabel}` : typeLabel;
    } else {
        nameEl.textContent = 'No file attached to this chapter';
        metaEl.textContent = 'Only video/audio lecture is uploaded';
    }
}

async function viewActiveChapterFile(pptIdOverride = null) {
    const targetId = pptIdOverride ? normId(pptIdOverride) : normId(activePlayingPptId);
    const ppt = (currentLoadedPpts || []).find(p => normId(p.id) === targetId);
    if (!ppt || !ppt.original_filename || ppt.has_file === false) {
        showToast('No attached file available to view', 'warning');
        return;
    }
    const modal = document.getElementById('modal-chapter-file-viewer');
    const nameEl = document.getElementById('chapter-file-viewer-name');
    const bodyEl = document.getElementById('chapter-file-viewer-body');
    if (!modal || !bodyEl) return;

    if (nameEl) nameEl.textContent = ppt.original_filename;
    const ext = ppt.original_filename.includes('.') ? ppt.original_filename.split('.').pop().toLowerCase() : '';
    const inlineUrl = `/api/course-ppts/${ppt.id}/download?type=file&inline=1&_t=${Date.now()}`;
    const isStudentViewer = !!(currentUser && currentUser.role === 'student');
    const pdfViewerHash = isStudentViewer ? '#toolbar=0&navpanes=0' : '';

    if (ext === 'pdf') {
        bodyEl.innerHTML = `<iframe src="${inlineUrl}${pdfViewerHash}" style="width: 100%; height: 100%; min-height: 520px; border: none; border-radius: 8px; background: #fff; align-self: stretch;" title="${esc(ppt.original_filename)}"></iframe>`;
        modal.classList.add('visible');
        return;
    }

    if (['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'].includes(ext)) {
        bodyEl.innerHTML = `<img src="${inlineUrl}" alt="${esc(ppt.original_filename)}" style="max-width: 100%; max-height: 65vh; object-fit: contain; border-radius: 8px;">`;
        modal.classList.add('visible');
        return;
    }

    if (['txt', 'log', 'md', 'json', 'xml'].includes(ext)) {
        bodyEl.innerHTML = '<div style="padding: 1.5rem; color: var(--text-muted); font-size: 0.88rem;">Loading file preview...</div>';
        modal.classList.add('visible');
        try {
            const res = await fetch(inlineUrl);
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const text = await res.text();
            bodyEl.innerHTML = `<pre style="width: 100%; margin: 0; padding: 1.25rem; font-size: 0.84rem; color: var(--text-main); white-space: pre-wrap; word-break: break-word; align-self: flex-start;">${esc(text)}</pre>`;
        } catch (err) {
            bodyEl.innerHTML = '<div style="margin: 1.5rem; padding: 0.65rem 1rem; background: #dc2626; color: #ffffff; border: 1px solid #b91c1c; border-radius: 8px; font-weight: 600;">Failed to load file preview.</div>';
        }
        return;
    }

    if (['ppt', 'pptx', 'doc', 'docx', 'xls', 'xlsx', 'odp', 'odt', 'ods', 'rtf', 'csv', 'tsv'].includes(ext)) {
        bodyEl.innerHTML = '<div style="padding: 2rem; color: var(--text-muted); font-size: 0.9rem;">Rendering document preview...</div>';
        modal.classList.add('visible');
        try {
            const res = await fetch(`/api/course-ppts/${ppt.id}/preview?_t=${Date.now()}`);
            const json = await res.json();
            if (!res.ok || json.status !== 'success' || !json.data) {
                throw new Error(json.message || 'Preview unavailable');
            }
            const pData = json.data;
            if (pData.preview_type === 'pdf' && pData.pdf_url) {
                bodyEl.innerHTML = `<iframe src="${pData.pdf_url}${pdfViewerHash}" style="width: 100%; height: 100%; min-height: 520px; border: none; border-radius: 8px; background: #fff; align-self: stretch;" title="${esc(ppt.original_filename)}"></iframe>`;
                return;
            }
            if (pData.preview_type === 'visual_slides' || pData.preview_type === 'slides') {
                const slides = Array.isArray(pData.slides) ? pData.slides : [];
                if (slides.length === 0) {
                    bodyEl.innerHTML = '<div style="padding: 2rem; color: var(--text-muted);">No slide content found in this presentation.</div>';
                    return;
                }
                const isVisual = pData.preview_type === 'visual_slides';
                const aspectRatio = Number(pData.aspect_ratio) > 0 ? Number(pData.aspect_ratio) : (16 / 9);
                const logicalW = 1280;
                const logicalH = Math.round(logicalW / aspectRatio);
                const thumbScale = (154 / logicalW).toFixed(5);
                window._activePptPreviewSlides = slides;
                window._activePptSlideIdx = 0;
                window._activePptPreviewMeta = {
                    isVisual,
                    logicalW,
                    logicalH,
                    media: pData.media || {}
                };

                bodyEl.innerHTML = `
                    <div class="ppt-viewer-shell">
                        <div class="ppt-thumb-rail" id="ppt-viewer-thumb-rail">
                            ${slides.map((sl, idx) => `
                                <button type="button" class="ppt-thumb-item ${idx === 0 ? 'active' : ''}" data-slide-idx="${idx}" onclick="selectPptPreviewSlide(${idx})" title="${esc(sl.title || ('Slide ' + (idx + 1)))}">
                                    <span class="ppt-thumb-num">${sl.number || (idx + 1)}</span>
                                    <div class="ppt-thumb-preview" style="aspect-ratio: ${aspectRatio};">
                                        ${isVisual
                                            ? `<div style="position:absolute; left:0; top:0; width:${logicalW}px; height:${logicalH}px; transform:scale(${thumbScale}); transform-origin:top left; pointer-events:none;">${buildVisualPptSlideHtml(sl, pData.media || {}, logicalW, logicalH)}</div>`
                                            : `<div style="padding:0.3rem;"><div class="ppt-thumb-title">${esc(sl.title || ('Slide ' + (idx + 1)))}</div></div>`}
                                    </div>
                                </button>
                            `).join('')}
                        </div>
                        <div class="ppt-stage-wrap">
                            <div class="ppt-stage-canvas" id="ppt-viewer-stage-canvas"></div>
                            <div class="ppt-stage-footer">
                                <button type="button" class="ppt-nav-btn" id="btn-ppt-prev-slide" onclick="stepPptPreviewSlide(-1)">&laquo; Previous</button>
                                <span id="ppt-slide-counter" style="font-weight: 600;">Slide 1 of ${slides.length}</span>
                                <button type="button" class="ppt-nav-btn" id="btn-ppt-next-slide" onclick="stepPptPreviewSlide(1)">Next &raquo;</button>
                            </div>
                        </div>
                    </div>
                `;
                if (!window._pptViewerKeyBound) {
                    window._pptViewerKeyBound = true;
                    document.addEventListener('keydown', (ev) => {
                        const viewer = document.getElementById('modal-chapter-file-viewer');
                        if (!viewer || !viewer.classList.contains('visible')) return;
                        if (!document.getElementById('ppt-viewer-stage-canvas')) return;
                        if (ev.key === 'ArrowRight' || ev.key === 'ArrowDown') {
                            ev.preventDefault();
                            stepPptPreviewSlide(1);
                        } else if (ev.key === 'ArrowLeft' || ev.key === 'ArrowUp') {
                            ev.preventDefault();
                            stepPptPreviewSlide(-1);
                        }
                    });
                    window.addEventListener('resize', () => {
                        const viewer = document.getElementById('modal-chapter-file-viewer');
                        if (viewer && viewer.classList.contains('visible') && document.getElementById('ppt-viewer-stage-canvas')) {
                            selectPptPreviewSlide(window._activePptSlideIdx || 0);
                        }
                    });
                }
                requestAnimationFrame(() => selectPptPreviewSlide(0));
            } else if (pData.preview_type === 'document') {
                const paras = Array.isArray(pData.paragraphs) ? pData.paragraphs : [];
                bodyEl.innerHTML = `
                    <div style="width: 100%; padding: 1.25rem 1.5rem; align-self: flex-start; box-sizing: border-box;">
                        ${paras.length > 0
                            ? paras.map(p => `<p style="margin: 0 0 0.65rem 0; font-size: 0.88rem; line-height: 1.6; color: var(--text-main);">${esc(p)}</p>`).join('')
                            : '<div style="color: var(--text-muted);">No readable text found in document.</div>'}
                    </div>
                `;
            } else if (pData.preview_type === 'table') {
                const rows = Array.isArray(pData.rows) ? pData.rows : [];
                if (rows.length === 0) {
                    bodyEl.innerHTML = '<div style="padding: 2rem; color: var(--text-muted);">No rows found in spreadsheet.</div>';
                    return;
                }
                const headerRow = rows[0] || [];
                const dataRows = rows.slice(1);
                bodyEl.innerHTML = `
                    <div style="width: 100%; overflow: auto; align-self: flex-start;">
                        <table class="bulk-preview-table" style="width: 100%; border-collapse: collapse; font-size: 0.8rem;">
                            <thead>
                                <tr>${headerRow.map(h => `<th style="padding: 0.55rem 0.75rem; text-align: left; border-bottom: 1px solid var(--border-subtle);">${esc(String(h ?? ''))}</th>`).join('')}</tr>
                            </thead>
                            <tbody>
                                ${dataRows.map(r => `<tr>${(Array.isArray(r) ? r : Object.values(r || {})).map(c => `<td style="padding: 0.45rem 0.75rem; border-bottom: 1px solid var(--border-subtle);">${esc(String(c ?? ''))}</td>`).join('')}</tr>`).join('')}
                            </tbody>
                        </table>
                    </div>
                `;
            } else if (pData.preview_type === 'text') {
                bodyEl.innerHTML = `<pre style="width: 100%; margin: 0; padding: 1.25rem; font-size: 0.84rem; color: var(--text-main); white-space: pre-wrap; word-break: break-word; align-self: flex-start;">${esc(pData.text || '')}</pre>`;
            } else {
                bodyEl.innerHTML = `
                    <div style="text-align: center; padding: 2.5rem 1.5rem; max-width: 440px;">
                        <svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" style="color: var(--gold-light); margin-bottom: 0.75rem;"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline></svg>
                        <div style="font-size: 0.98rem; font-weight: 700; color: var(--text-main); margin-bottom: 0.35rem; word-break: break-word;">${esc(ppt.original_filename)}</div>
                        <div style="font-size: 0.82rem; color: var(--text-muted);">Browser inline preview is not supported for this file format.</div>
                    </div>
                `;
            }
        } catch (err) {
            bodyEl.innerHTML = `<div style="margin: 1.5rem; padding: 0.65rem 1rem; background: #dc2626; color: #ffffff; border: 1px solid #b91c1c; border-radius: 8px; font-weight: 600;">${esc(err.message || 'Failed to preview attached file.')}</div>`;
        }
        return;
    }

    bodyEl.innerHTML = `
        <div style="text-align: center; padding: 2.5rem 1.5rem; max-width: 440px;">
            <svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" style="color: var(--gold-light); margin-bottom: 0.75rem;"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline></svg>
            <div style="font-size: 0.98rem; font-weight: 700; color: var(--text-main); margin-bottom: 0.35rem; word-break: break-word;">${esc(ppt.original_filename)}</div>
            <div style="font-size: 0.82rem; color: var(--text-muted);">
                ${esc(ppt.file_type || 'FILE')}${ppt.file_size_formatted ? ' • ' + esc(ppt.file_size_formatted) : ''}<br>
                Browser inline preview is not supported for this file format.
            </div>
        </div>
    `;
    modal.classList.add('visible');
}
window.viewActiveChapterFile = viewActiveChapterFile;

function buildVisualPptSlideHtml(sl, mediaMap, logicalW, logicalH) {
    const bg = sl.bg || '#FFFFFF';
    const elements = Array.isArray(sl.elements) ? sl.elements : [];
    const alignMap = { ctr: 'center', r: 'right', l: 'left', just: 'justify' };
    const valignMap = { center: 'center', bottom: 'flex-end', top: 'flex-start' };

    const itemsHtml = elements.map(el => {
        if (el.kind === 'image') {
            const src = mediaMap[el.media_key];
            if (!src) return '';
            return `<img src="${src}" alt="Slide element" style="position:absolute; left:${el.x}%; top:${el.y}%; width:${el.w}%; height:${el.h}%; object-fit:contain; pointer-events:none;">`;
        }
        if (el.kind === 'line') {
            const col = el.border_color || '#22272E';
            const bw = Math.max(1, Number(el.border_width) || 1);
            if (el.h === 0 || el.h < 0.4) {
                return `<div style="position:absolute; left:${el.x}%; top:${el.y}%; width:${el.w}%; height:0; border-top:${bw}px solid ${col}; pointer-events:none;"></div>`;
            }
            return `<div style="position:absolute; left:${el.x}%; top:${el.y}%; width:0; height:${el.h}%; border-left:${bw}px solid ${col}; pointer-events:none;"></div>`;
        }
        if (el.kind === 'table') {
            const rowsHtml = (Array.isArray(el.rows) ? el.rows : []).map(row =>
                `<tr>${row.map(c => `<td style="border:1px solid #cbd5e1; padding:4px 6px; font-size:12px; color:#1e293b; ${c.fill ? 'background:' + c.fill + ';' : ''}">${esc(c.text || '')}</td>`).join('')}</tr>`
            ).join('');
            return `<table style="position:absolute; left:${el.x}%; top:${el.y}%; width:${el.w}%; height:${el.h}%; border-collapse:collapse; table-layout:fixed;"><tbody>${rowsHtml}</tbody></table>`;
        }
        if (el.kind === 'shape') {
            if (el.shape === 'leftRightArrow' && el.fill) {
                return `<svg viewBox="0 0 100 100" preserveAspectRatio="none" style="position:absolute; left:${el.x}%; top:${el.y}%; width:${el.w}%; height:${el.h}%; pointer-events:none;"><polygon points="0,50 7,0 7,30 93,30 93,0 100,50 93,100 93,70 7,70 7,100" fill="${el.fill}"/></svg>`;
            }
            if (el.shape === 'rightArrow' && el.fill) {
                return `<svg viewBox="0 0 100 100" preserveAspectRatio="none" style="position:absolute; left:${el.x}%; top:${el.y}%; width:${el.w}%; height:${el.h}%; pointer-events:none;"><polygon points="0,30 85,30 85,0 100,50 85,100 85,70 0,70" fill="${el.fill}"/></svg>`;
            }
            if (el.shape === 'leftArrow' && el.fill) {
                return `<svg viewBox="0 0 100 100" preserveAspectRatio="none" style="position:absolute; left:${el.x}%; top:${el.y}%; width:${el.w}%; height:${el.h}%; pointer-events:none;"><polygon points="0,50 15,0 15,30 100,30 100,70 15,70 15,100" fill="${el.fill}"/></svg>`;
            }
            if (el.shape === 'rtTriangle' && el.fill) {
                let pts = '0,0 100,100 0,100';
                if (el.flipH && el.flipV) pts = '100,100 0,0 100,0';
                else if (el.flipH) pts = '100,0 0,100 100,100';
                else if (el.flipV) pts = '0,100 100,0 0,0';
                return `<svg viewBox="0 0 100 100" preserveAspectRatio="none" style="position:absolute; left:${el.x}%; top:${el.y}%; width:${el.w}%; height:${el.h}%; pointer-events:none;"><polygon points="${pts}" fill="${el.fill}"/></svg>`;
            }

            let radius = '0px';
            if (el.shape === 'ellipse') radius = '50%';
            else if (el.shape === 'roundRect' || el.shape === 'round1Rect') radius = '8px';

            const bgStyle = el.fill ? `background:${el.fill};` : '';
            const borderStyle = (el.border_color && el.border_width > 0)
                ? `border:${el.border_width}px solid ${el.border_color};`
                : '';
            const jc = valignMap[el.valign] || 'flex-start';
            const padArr = Array.isArray(el.pad) && el.pad.length === 4 ? el.pad : [5, 10, 5, 10];
            const padStyle = `padding:${padArr[0]}px ${padArr[1]}px ${padArr[2]}px ${padArr[3]}px;`;

            const parasHtml = (Array.isArray(el.paragraphs) ? el.paragraphs : []).map(p => {
                const ta = alignMap[p.align] || 'left';
                const marL = Number(p.marL) || 0;
                const indent = Number(p.indent) || 0;
                const spcAft = Number(p.spcAft) ? Math.round(Number(p.spcAft) * 1.333) : 4;
                const spcBef = Number(p.spcBef) ? Math.round(Number(p.spcBef) * 1.333) : 0;

                const runsHtml = (Array.isArray(p.runs) ? p.runs : []).map(r => {
                    const px = Math.max(8, Math.round((Number(r.sz) || 14) * 1.333));
                    const fw = r.bold ? '700' : '400';
                    const fs = r.italic ? 'italic' : 'normal';
                    const col = r.color || '#1e293b';
                    return `<span style="font-size:${px}px; font-weight:${fw}; font-style:${fs}; color:${col}; white-space:pre-wrap;">${esc(r.text || '')}</span>`;
                }).join('');

                let bulletHtml = '';
                if (p.bullet) {
                    const firstRun = (p.runs && p.runs[0]) ? p.runs[0] : {};
                    const bPx = Math.max(10, Math.round((Number(firstRun.sz) || 14) * 1.333));
                    const bCol = firstRun.color || '#1e293b';
                    const bChar = p.buChar || (Number(p.lvl) > 0 ? '◦' : '•');
                    const gapPx = indent < 0 ? Math.max(6, Math.abs(indent) - 10) : 8;
                    bulletHtml = `<span style="display:inline-block; min-width:${gapPx}px; font-size:${bPx}px; color:${bCol};">${esc(bChar)}</span>`;
                }

                return `<div style="text-align:${ta}; line-height:1.28; margin:${spcBef}px 0 ${spcAft}px ${marL}px; text-indent:${indent}px; width:calc(100% - ${marL}px);">${bulletHtml}${runsHtml}</div>`;
            }).join('');

            return `<div style="position:absolute; left:${el.x}%; top:${el.y}%; width:${el.w}%; height:${el.h}%; ${bgStyle} ${borderStyle} border-radius:${radius}; box-sizing:border-box; ${padStyle} display:flex; flex-direction:column; justify-content:${jc}; overflow:visible;">${parasHtml}</div>`;
        }
        return '';
    }).join('');

    return `<div class="ppt-visual-canvas" style="width:${logicalW}px; height:${logicalH}px; background:${bg};">${itemsHtml}</div>`;
}

function selectPptPreviewSlide(index) {
    const slides = window._activePptPreviewSlides || [];
    if (!slides.length) return;
    const idx = Math.min(Math.max(0, parseInt(index, 10) || 0), slides.length - 1);
    window._activePptSlideIdx = idx;

    const sl = slides[idx];
    const meta = window._activePptPreviewMeta || { isVisual: false, logicalW: 1280, logicalH: 720, media: {} };
    const stage = document.getElementById('ppt-viewer-stage-canvas');
    if (stage) {
        if (meta.isVisual) {
            const availW = Math.max(320, (stage.clientWidth || 880) - 32);
            const availH = Math.max(200, (stage.clientHeight || 500) - 28);
            const scale = Math.min(availW / meta.logicalW, availH / meta.logicalH, 1.0);
            const dispW = Math.round(meta.logicalW * scale);
            const dispH = Math.round(meta.logicalH * scale);
            stage.innerHTML = `
                <div class="ppt-visual-stage-frame" style="width:${dispW}px; height:${dispH}px;">
                    <div style="width:${meta.logicalW}px; height:${meta.logicalH}px; transform:scale(${scale}); transform-origin:top left;">
                        ${buildVisualPptSlideHtml(sl, meta.media || {}, meta.logicalW, meta.logicalH)}
                    </div>
                </div>
            `;
        } else {
            stage.innerHTML = `
                <div class="ppt-slide-card">
                    <div class="ppt-slide-card-header">${esc(sl.title || ('Slide ' + (idx + 1)))}</div>
                    ${Array.isArray(sl.paragraphs) && sl.paragraphs.length > 0 ? `
                        <ul class="ppt-slide-card-list">
                            ${sl.paragraphs.map(line => `<li>${esc(line)}</li>`).join('')}
                        </ul>
                    ` : ''}
                    ${Array.isArray(sl.images) && sl.images.length > 0 ? `
                        <div class="ppt-slide-card-images">
                            ${sl.images.map(src => `<img src="${src}" alt="Slide ${sl.number || (idx + 1)} visual">`).join('')}
                        </div>
                    ` : ''}
                </div>
            `;
        }
    }

    document.querySelectorAll('#ppt-viewer-thumb-rail .ppt-thumb-item').forEach((el, tIdx) => {
        const isActive = tIdx === idx;
        el.classList.toggle('active', isActive);
        if (isActive && typeof el.scrollIntoView === 'function') {
            el.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }
    });

    const counter = document.getElementById('ppt-slide-counter');
    if (counter) counter.textContent = `Slide ${idx + 1} of ${slides.length}`;
    const prevBtn = document.getElementById('btn-ppt-prev-slide');
    const nextBtn = document.getElementById('btn-ppt-next-slide');
    if (prevBtn) prevBtn.disabled = idx <= 0;
    if (nextBtn) nextBtn.disabled = idx >= slides.length - 1;
}
window.selectPptPreviewSlide = selectPptPreviewSlide;

function stepPptPreviewSlide(delta) {
    const current = window._activePptSlideIdx || 0;
    selectPptPreviewSlide(current + delta);
}
window.stepPptPreviewSlide = stepPptPreviewSlide;

function downloadActiveChapterFile(event) {
    if (currentUser && currentUser.role === 'student') {
        return;
    }
    const ppt = (currentLoadedPpts || []).find(p => normId(p.id) === normId(activePlayingPptId));
    if (!ppt || !ppt.original_filename || ppt.has_file === false) {
        showToast('No attached file available to download', 'warning');
        return;
    }
    downloadCourseAsset(ppt.id, 'file', event, true);
}
window.downloadActiveChapterFile = downloadActiveChapterFile;

function toggleClassroomSort(field) {
    if (classroomSortField === field) {
        classroomSortDir = (classroomSortDir === 'asc') ? 'desc' : 'asc';
    } else {
        classroomSortField = field;
        classroomSortDir = (field === 'modified') ? 'desc' : 'asc';
    }
    classroomChaptersCurrentPage = 1;
    renderCoursePpts(currentLoadedPpts, currentLoadedCanUpload);
}
window.toggleClassroomSort = toggleClassroomSort;

function updateClassroomDeleteButtonState() {
    const btn = document.getElementById('btn-delete-selected-chapters');
    if (!btn) return;
    const count = selectedChapterIds.size;
    const span = btn.querySelector('span');
    if (span) {
        span.textContent = count > 0 ? `Delete (${count})` : 'Delete';
    }
    btn.style.opacity = count > 0 ? '1' : '0.55';
}

function toggleChapterCheckbox(pptId, checked) {
    const idNum = normId(pptId);
    if (checked) {
        selectedChapterIds.add(idNum);
    } else {
        selectedChapterIds.delete(idNum);
    }
    const selectAll = document.getElementById('chapters-select-all');
    const rowBoxes = Array.from(document.querySelectorAll('.chapter-row-checkbox'));
    if (selectAll && rowBoxes.length > 0) {
        selectAll.checked = rowBoxes.every(cb => cb.checked);
    }
    updateClassroomDeleteButtonState();
}
window.toggleChapterCheckbox = toggleChapterCheckbox;

function toggleAllChapterCheckboxes(checked) {
    const rowBoxes = document.querySelectorAll('.chapter-row-checkbox');
    rowBoxes.forEach(cb => {
        cb.checked = checked;
        const idNum = normId(cb.value);
        if (checked) {
            selectedChapterIds.add(idNum);
        } else {
            selectedChapterIds.delete(idNum);
        }
    });
    updateClassroomDeleteButtonState();
}
window.toggleAllChapterCheckboxes = toggleAllChapterCheckboxes;

function changeClassroomChapterPage(newPage) {
    classroomChaptersCurrentPage = newPage;
    renderCoursePpts(currentLoadedPpts, currentLoadedCanUpload);
}
window.changeClassroomChapterPage = changeClassroomChapterPage;

function buildPaginationBarHtml(options) {
    const {
        currentPage,
        totalItems,
        pageSize,
        itemSingular,
        itemPlural,
        onPageChangeFn,
        barClass = 'classroom-pagination-bar',
        barStyle = 'display: flex; justify-content: space-between; align-items: center; margin-top: 1.25rem; padding: 0.85rem 0.5rem 0.35rem 0.5rem; flex-wrap: wrap; gap: 0.75rem; border-top: 1px solid var(--border-subtle);'
    } = options;

    if (!totalItems || totalItems <= 0) return '';

    const totalPages = Math.max(1, Math.ceil(totalItems / pageSize));
    const safePage = Math.min(Math.max(1, currentPage), totalPages);
    const startIndex = (safePage - 1) * pageSize;
    const endIndex = Math.min(startIndex + pageSize, totalItems);
    const unitLabel = totalItems === 1 ? itemSingular : itemPlural;

    let pageButtons = '';
    const pageList = [];
    for (let i = 1; i <= totalPages; i++) {
        if (i === 1 || i === totalPages || (i >= safePage - 2 && i <= safePage + 2)) {
            pageList.push(i);
        } else if (pageList[pageList.length - 1] !== '...') {
            pageList.push('...');
        }
    }
    pageList.forEach(p => {
        if (p === '...') {
            pageButtons += `<span class="pagination-ellipsis" style="padding: 0 0.35rem; color: var(--text-muted); user-select: none;">&hellip;</span>`;
        } else {
            pageButtons += `
                <button type="button" class="btn-card btn-pagination ${p === safePage ? 'active' : ''}" onclick="${onPageChangeFn}(${p})">
                    ${p}
                </button>
            `;
        }
    });

    const paginationControls = `
        <div style="display: flex; align-items: center; gap: 0.35rem; flex-wrap: wrap;">
            <button type="button" class="btn-card btn-pagination" ${safePage === 1 ? 'disabled style="opacity: 0.45; cursor: not-allowed;"' : `onclick="${onPageChangeFn}(${safePage - 1})"`}>
                &laquo; Prev
            </button>
            ${pageButtons}
            <button type="button" class="btn-card btn-pagination" ${safePage === totalPages ? 'disabled style="opacity: 0.45; cursor: not-allowed;"' : `onclick="${onPageChangeFn}(${safePage + 1})"`}>
                Next &raquo;
            </button>
        </div>
    `;

    return `
        <div class="${barClass}" style="${barStyle}">
            <div style="font-size: 0.84rem; color: var(--text-muted);">
                Showing <span style="font-weight: 700; color: var(--text-main);">${startIndex + 1}-${endIndex}</span> of <span style="font-weight: 700; color: var(--text-main);">${totalItems}</span> ${unitLabel}
            </div>
            ${paginationControls}
        </div>
    `;
}

function getChapterStatus(pptId) {
    try {
        return localStorage.getItem('chapter_status_' + pptId) || 'not_started';
    } catch (e) {
        return 'not_started';
    }
}

function changeChapterStatus(pptId, newStatus) {
    try {
        localStorage.setItem('chapter_status_' + pptId, newStatus);
    } catch (e) {}
    const sel = document.getElementById(`chapter-status-select-${pptId}`);
    if (sel) {
        sel.className = `chapter-status-select status-${newStatus}`;
    }
}
window.changeChapterStatus = changeChapterStatus;

function renderCoursePpts(ppts, canUpload) {
    currentLoadedPpts = ppts || [];
    currentLoadedCanUpload = !!canUpload;
    const container = document.getElementById('classroom-ppt-container');
    if (!container) return;

    // Prune any stale IDs no longer in loaded chapters
    const validIds = new Set(currentLoadedPpts.map(p => normId(p.id)));
    Array.from(selectedChapterIds).forEach(id => {
        if (!validIds.has(id)) selectedChapterIds.delete(id);
    });
    updateClassroomDeleteButtonState();

    // If a video lecture is currently active, ensure the PPT library remains hidden below
    const pptCard = document.getElementById('classroom-ppt-card');
    if (pptCard) {
        pptCard.style.display = activePlayingPptId ? 'none' : 'block';
    }

    if (!ppts || ppts.length === 0) {
        container.innerHTML = `
            <div style="text-align: center; padding: 2.75rem 1.5rem; background: rgba(255,255,255,0.015); border: 1px dashed var(--border-subtle); border-radius: 10px;">
                <svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" style="color: var(--text-dim); margin-bottom: 0.75rem;"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect><line x1="8" y1="21" x2="16" y2="21"></line><line x1="12" y1="17" x2="12" y2="21"></line></svg>
                <div style="font-size: 0.95rem; font-weight: 600; color: var(--text-main); margin-bottom: 0.35rem;">
                    No chapters have been added to this course yet.
                </div>
                <div style="font-size: 0.82rem; color: var(--text-muted); max-width: 440px; margin: 0 auto; line-height: 1.45;">
                    ${canUpload ? 'Upload chapters with lecture videos and supporting files for this course using the Add button.' : 'Chapters and lectures published by instructors will appear here.'}
                </div>
                ${canUpload ? `
                    <div style="margin-top: 1rem;">
                        <button class="btn-admin gold" onclick="openAddPptModal()" style="display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.5rem 1rem; font-weight: 600;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                            <span>Add</span>
                        </button>
                    </div>
                ` : ''}
            </div>
        `;
        return;
    }

    // Apply sorting across all loaded chapters before paginating
    let sortedPpts = [...ppts];
    if (classroomSortField === 'title') {
        sortedPpts.sort((a, b) => {
            const cmp = String(a.title || '').localeCompare(String(b.title || ''), undefined, { sensitivity: 'base' });
            return classroomSortDir === 'asc' ? cmp : -cmp;
        });
    } else if (classroomSortField === 'modified') {
        sortedPpts.sort((a, b) => {
            const ta = Number(a.timemodified || a.timecreated || 0);
            const tb = Number(b.timemodified || b.timecreated || 0);
            return classroomSortDir === 'asc' ? (ta - tb) : (tb - ta);
        });
    }

    const totalChapters = sortedPpts.length;
    const totalPages = Math.max(1, Math.ceil(totalChapters / classroomChaptersPageSize));
    if (classroomChaptersCurrentPage > totalPages) classroomChaptersCurrentPage = totalPages;
    if (classroomChaptersCurrentPage < 1) classroomChaptersCurrentPage = 1;

    const startIndex = (classroomChaptersCurrentPage - 1) * classroomChaptersPageSize;
    const endIndex = Math.min(startIndex + classroomChaptersPageSize, totalChapters);
    const pageChapters = sortedPpts.slice(startIndex, endIndex);

    const titleSortIcon = classroomSortField === 'title' ? (classroomSortDir === 'asc' ? '&#9650;' : '&#9660;') : '&#8645;';
    const modSortIcon = classroomSortField === 'modified' ? (classroomSortDir === 'asc' ? '&#9650;' : '&#9660;') : '&#8645;';
    const allPageChecked = canUpload && pageChapters.length > 0 && pageChapters.every(p => selectedChapterIds.has(normId(p.id)));
    const isStudentUser = !!(currentUser && currentUser.role === 'student');

    let html = `
        <table class="ppt-table" style="table-layout: auto; width: 100%;">
            <thead>
                <tr>
                    ${canUpload ? `
                    <th style="width: 40px; text-align: center;">
                        <input type="checkbox" id="chapters-select-all" class="chapter-checkbox" ${allPageChecked ? 'checked' : ''} onchange="toggleAllChapterCheckboxes(this.checked)" title="Select all chapters on this page" aria-label="Select all chapters">
                    </th>
                    ` : ''}
                    <th class="th-sortable ${classroomSortField === 'title' ? 'sort-active' : ''}" style="min-width: 220px; text-align: left;" onclick="toggleClassroomSort('title')" title="Sort by Chapter Name">
                        <span>Chapter Name</span><span class="sort-indicator">${titleSortIcon}</span>
                    </th>
                    <th style="width: 170px; min-width: 150px; text-align: left;">Course Status</th>
                    <th class="th-sortable ${classroomSortField === 'modified' ? 'sort-active' : ''}" style="width: 180px; min-width: 160px; text-align: left;" onclick="toggleClassroomSort('modified')" title="Sort by Modified Date">
                        <span>Modified</span><span class="sort-indicator">${modSortIcon}</span>
                    </th>
                    <th style="width: 110px; white-space: nowrap; text-align: center;">Action</th>
                </tr>
            </thead>
            <tbody>
    `;

    pageChapters.forEach(p => {
        const pId = normId(p.id);
        const isPlayingThis = (activePlayingPptId === pId);
        const safeTitle = escJs(p.title);
        const chStatus = getChapterStatus(pId);
        const isChecked = selectedChapterIds.has(pId);
        const hasAttachedFile = !!(p.original_filename && p.has_file !== false);
        const rawModTime = p.timemodified || p.timecreated || p.timecreated_formatted;

        html += `
            <tr class="${isPlayingThis ? 'active-playing-row' : ''}">
                ${canUpload ? `
                <td style="text-align: center;">
                    <input type="checkbox" class="chapter-checkbox chapter-row-checkbox" value="${pId}" ${isChecked ? 'checked' : ''} onchange="toggleChapterCheckbox('${pId}', this.checked)" aria-label="Select chapter ${esc(p.title)}">
                </td>
                ` : ''}
                <td style="text-align: left;">
                    <div style="display: flex; align-items: center; gap: 0.55rem; flex-wrap: wrap;">
                        <div class="ppt-title-link" onclick="playPptVideo('${pId}', '${safeTitle}')" title="Click to watch lecture video">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" style="color: var(--amc-crimson); flex-shrink: 0;"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>
                            <span style="font-weight: 600; color: var(--text-main); font-size: 0.92rem;">${esc(p.title)}</span>
                        </div>
                        ${isPlayingThis ? '<span class="playing-pulse-indicator"><span class="playing-dot"></span>PLAYING</span>' : ''}
                    </div>
                </td>
                <td style="text-align: left;">
                    <select id="chapter-status-select-${pId}" class="chapter-status-select status-${chStatus}" onchange="changeChapterStatus('${pId}', this.value)">
                        <option value="not_started" ${chStatus === 'not_started' ? 'selected' : ''}>Not Started</option>
                        <option value="in_progress" ${chStatus === 'in_progress' ? 'selected' : ''}>In Progress</option>
                        <option value="complete" ${chStatus === 'complete' ? 'selected' : ''}>Complete</option>
                    </select>
                </td>
                <td style="text-align: left;">
                    <div style="display: flex; align-items: center; gap: 0.45rem; color: var(--text-muted); font-size: 0.84rem;">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color: var(--text-dim); flex-shrink: 0;"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
                        <span class="ppt-time-val" data-raw-time="${rawModTime}">${esc(formatDateTime(rawModTime))}</span>
                    </div>
                </td>
                <td style="width: ${isStudentUser ? '70px' : '145px'}; white-space: nowrap; text-align: center;">
                    <div style="display: flex; align-items: center; justify-content: center; gap: 0.45rem;">
                        <button type="button" class="btn-card btn-table-action" onclick="viewActiveChapterFile('${pId}')" ${hasAttachedFile ? '' : 'disabled'} style="width: 32px; height: 32px; padding: 0; display: inline-flex; align-items: center; justify-content: center; ${hasAttachedFile ? '' : 'opacity: 0.4; cursor: not-allowed;'}" title="${hasAttachedFile ? 'View Attached File' : 'No attached file'}" aria-label="View Attached File">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                        ${canUpload ? `
                        <button class="btn-card btn-table-action btn-edit-ppt" onclick="openEditPptModal('${pId}')" style="width: 32px; height: 32px; padding: 0; display: inline-flex; align-items: center; justify-content: center;" title="Edit Chapter" aria-label="Edit Chapter">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                        </button>
                        ` : ''}
                        ${!isStudentUser ? `
                        <div class="download-dropdown-wrap">
                            <button class="btn-card btn-table-action btn-download-trigger" id="btn-download-${pId}" onclick="toggleDownloadDropdown('${pId}', event)" style="width: 32px; height: 32px; padding: 0; display: inline-flex; align-items: center; justify-content: center;" title="Download Options" aria-label="Download Options" aria-haspopup="true">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                            </button>
                            <div id="download-dropdown-${pId}" class="download-dropdown-menu" style="display: none;">
                                <div class="download-dropdown-header">Download Options</div>
                                <button type="button" class="download-dropdown-item ${p.has_media ? '' : 'item-disabled'}" onclick="downloadCourseAsset('${pId}', 'video', event, ${p.has_media ? 'true' : 'false'})">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="23 7 16 12 23 17 23 7"></polygon><rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect></svg>
                                    <span>Download Video</span>
                                </button>
                                <button type="button" class="download-dropdown-item ${hasAttachedFile ? '' : 'item-disabled'}" onclick="downloadCourseAsset('${pId}', 'file', event, ${hasAttachedFile ? 'true' : 'false'})">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><line x1="10" y1="9" x2="8" y2="9"></line></svg>
                                    <span>Download Files</span>
                                </button>
                                <button type="button" class="download-dropdown-item download-item-all" onclick="downloadCourseAsset('${pId}', 'all', event)">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path><polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline><line x1="12" y1="22.08" x2="12" y2="12"></line></svg>
                                    <span>Download All Attachments</span>
                                </button>
                            </div>
                        </div>
                        ` : ''}
                    </div>
                </td>
            </tr>
        `;
    });

    html += `
            </tbody>
        </table>
    `;

    if (totalChapters > 0) {
        html += buildPaginationBarHtml({
            currentPage: classroomChaptersCurrentPage,
            totalItems: totalChapters,
            pageSize: classroomChaptersPageSize,
            itemSingular: 'chapter',
            itemPlural: 'chapters',
            onPageChangeFn: 'changeClassroomChapterPage'
        });
    }

    container.innerHTML = html;
}

function openAddPptModal() {
    if (!activeCourseId) {
        showToast('Please select a course first', 'error');
        return;
    }

    const course = courses.find(c => normId(c.id) === activeCourseId);
    const courseNameEl = document.getElementById('modal-ppt-course-name');
    if (courseNameEl && course) {
        courseNameEl.textContent = `${course.shortname} — ${course.fullname}`;
    }

    const titleH2 = document.getElementById('modal-add-ppt-title');
    if (titleH2) {
        titleH2.innerHTML = `
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color: var(--gold-light);"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="12" y1="18" x2="12" y2="12"></line><line x1="9" y1="15" x2="15" y2="15"></line></svg>
            Upload Chapter Details
        `;
    }

    const pptIdInp = document.getElementById('ppt-form-id');
    if (pptIdInp) pptIdInp.value = '';

    document.getElementById('ppt-form-course-id').value = activeCourseId;
    document.getElementById('ppt-form-title').value = '';
    document.getElementById('ppt-form-file').value = '';
    const mediaInput = document.getElementById('ppt-form-media-file');
    if (mediaInput) mediaInput.value = '';

    const slidesInp = document.getElementById('ppt-form-slides');
    if (slidesInp) slidesInp.value = '';

    const selInfo = document.getElementById('ppt-file-selected-info');
    if (selInfo) selInfo.style.display = 'none';

    const mediaSelInfo = document.getElementById('media-file-selected-info');
    if (mediaSelInfo) mediaSelInfo.style.display = 'none';

    const prog = document.getElementById('ppt-upload-progress-container');
    if (prog) prog.style.display = 'none';

    const errMsg = document.getElementById('ppt-upload-error-msg');
    if (errMsg) errMsg.style.display = 'none';

    const submitBtn = document.getElementById('btn-submit-ppt-upload');
    if (submitBtn) {
        submitBtn.disabled = false;
        document.getElementById('btn-submit-ppt-text').textContent = 'Submit';
    }
    const cancelBtn = document.getElementById('btn-cancel-ppt-upload');
    if (cancelBtn) cancelBtn.disabled = false;

    document.getElementById('modal-add-ppt').classList.add('visible');
}
window.openAddPptModal = openAddPptModal;

function openEditPptModal(pptId) {
    const ppt = (currentLoadedPpts || []).find(p => normId(p.id) === normId(pptId));
    if (!ppt) {
        showToast('Presentation record not found', 'error');
        return;
    }
    const cId = normId(ppt.course_id) || activeCourseId;
    const course = courses.find(c => normId(c.id) === cId);
    const courseNameEl = document.getElementById('modal-ppt-course-name');
    if (courseNameEl && course) {
        courseNameEl.textContent = `${course.shortname} — ${course.fullname}`;
    }

    const titleH2 = document.getElementById('modal-add-ppt-title');
    if (titleH2) {
        titleH2.innerHTML = `
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color: var(--gold-light);"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
            Edit Chapter Details
        `;
    }

    const pptIdInp = document.getElementById('ppt-form-id');
    if (pptIdInp) pptIdInp.value = ppt.id;

    document.getElementById('ppt-form-course-id').value = cId;
    document.getElementById('ppt-form-title').value = ppt.title || '';
    const slidesInpEdit = document.getElementById('ppt-form-slides');
    if (slidesInpEdit) slidesInpEdit.value = ppt.slide_count || '';
    document.getElementById('ppt-form-file').value = '';
    const mediaInput = document.getElementById('ppt-form-media-file');
    if (mediaInput) mediaInput.value = '';

    const selInfo = document.getElementById('ppt-file-selected-info');
    if (selInfo) selInfo.style.display = 'none';

    const mediaSelInfo = document.getElementById('media-file-selected-info');
    if (mediaSelInfo) mediaSelInfo.style.display = 'none';

    const prog = document.getElementById('ppt-upload-progress-container');
    if (prog) prog.style.display = 'none';

    const errMsg = document.getElementById('ppt-upload-error-msg');
    if (errMsg) errMsg.style.display = 'none';

    const submitBtn = document.getElementById('btn-submit-ppt-upload');
    if (submitBtn) {
        submitBtn.disabled = false;
        document.getElementById('btn-submit-ppt-text').textContent = 'Submit';
    }
    const cancelBtn = document.getElementById('btn-cancel-ppt-upload');
    if (cancelBtn) cancelBtn.disabled = false;

    document.getElementById('modal-add-ppt').classList.add('visible');
}
window.openEditPptModal = openEditPptModal;

function handlePptFileSelect(input) {
    const selInfo = document.getElementById('ppt-file-selected-info');
    const nameEl = document.getElementById('ppt-selected-filename');
    const sizeEl = document.getElementById('ppt-selected-filesize');
    const titleInput = document.getElementById('ppt-form-title');
    const errMsg = document.getElementById('ppt-upload-error-msg');

    if (errMsg) errMsg.style.display = 'none';

    if (input.files && input.files[0]) {
        const file = input.files[0];
        const ext = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : 'file';

        if (file.size > 100 * 1024 * 1024) {
            showToast('File exceeds 100MB limit', 'error');
            input.value = '';
            if (selInfo) selInfo.style.display = 'none';
            return;
        }

        const sizeFormatted = file.size > 1048576
            ? (file.size / 1048576).toFixed(1) + ' MB'
            : Math.round(file.size / 1024) + ' KB';

        if (nameEl) nameEl.textContent = file.name;
        if (sizeEl) sizeEl.textContent = `Size: ${sizeFormatted} • Type: ${ext.toUpperCase()}`;
        if (selInfo) selInfo.style.display = 'block';

        // Auto-fill presentation title if empty
        if (titleInput && !titleInput.value.trim()) {
            const rawBase = file.name.substring(0, file.name.lastIndexOf('.')) || file.name;
            titleInput.value = rawBase.replace(/[-_]+/g, ' ').trim();
        }
    } else {
        if (selInfo) selInfo.style.display = 'none';
    }
}

function handleMediaFileSelect(input) {
    const selInfo = document.getElementById('media-file-selected-info');
    const nameEl = document.getElementById('media-selected-filename');
    const sizeEl = document.getElementById('media-selected-filesize');
    const titleInput = document.getElementById('ppt-form-title');
    const errMsg = document.getElementById('ppt-upload-error-msg');

    if (errMsg) errMsg.style.display = 'none';

    if (input.files && input.files[0]) {
        const file = input.files[0];
        const ext = file.name.split('.').pop().toLowerCase();
        const allowedMedia = ['mp4', 'webm', 'mov', 'mkv', 'mp3', 'wav', 'm4a', 'aac', 'ogg', 'flac'];

        if (!allowedMedia.includes(ext)) {
            showToast('Invalid media format. Supported: .mp4, .webm, .mov, .mkv, .mp3, .wav, .m4a', 'error');
            input.value = '';
            if (selInfo) selInfo.style.display = 'none';
            return;
        }

        if (file.size > 3 * 1024 * 1024 * 1024) {
            showToast('Media file exceeds 3GB limit', 'error');
            input.value = '';
            if (selInfo) selInfo.style.display = 'none';
            return;
        }

        const isVideo = ['mp4', 'webm', 'mov', 'mkv'].includes(ext);
        const sizeFormatted = file.size >= 1073741824
            ? (file.size / 1073741824).toFixed(2) + ' GB'
            : (file.size > 1048576
                ? (file.size / 1048576).toFixed(1) + ' MB'
                : Math.round(file.size / 1024) + ' KB');

        if (nameEl) nameEl.textContent = file.name;
        if (sizeEl) sizeEl.textContent = `Size: ${sizeFormatted} • Type: ${isVideo ? 'VIDEO' : 'AUDIO'} (.${ext.toUpperCase()})`;
        if (selInfo) selInfo.style.display = 'block';

        // Auto-fill presentation title if still empty
        if (titleInput && !titleInput.value.trim()) {
            const rawBase = file.name.substring(0, file.name.lastIndexOf('.')) || file.name;
            titleInput.value = rawBase.replace(/[-_]+/g, ' ').trim();
        }
    } else {
        if (selInfo) selInfo.style.display = 'none';
    }
}

// ============================================================
// MICROSOFT ONEDRIVE STYLE FLOATING BACKGROUND UPLOAD CONTROLLER
// ============================================================
let activeChapterUploadXhr = null;
let activeChapterUploadDismissTimer = null;

function formatBytes(bytes) {
    if (!bytes || bytes <= 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
}

function showFloatingUploadWidget(itemTitle, isUpdate = false, isVideo = false) {
    if (activeChapterUploadDismissTimer) {
        clearTimeout(activeChapterUploadDismissTimer);
        activeChapterUploadDismissTimer = null;
    }

    const widget = document.getElementById('floating-upload-widget');
    if (!widget) return;

    widget.classList.remove('collapsed', 'completed', 'failed');
    widget.style.display = 'block';

    const iconWrap = document.getElementById('floating-upload-icon-wrap');
    if (iconWrap) {
        iconWrap.className = 'onedrive-header-icon uploading';
        iconWrap.innerHTML = `
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <polyline points="16 16 12 12 8 16"></polyline>
                <line x1="12" y1="12" x2="12" y2="21"></line>
                <path d="M20.39 18.39A5 5 0 0 0 18 9h-1.26A8 8 0 1 0 3 16.3"></path>
            </svg>
        `;
    }

    const itemIcon = document.getElementById('floating-item-filetype-icon');
    if (itemIcon) {
        if (isVideo) {
            itemIcon.innerHTML = `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><polygon points="23 7 16 12 23 17 23 7"></polygon><rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect></svg>`;
        } else {
            itemIcon.innerHTML = `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><line x1="10" y1="9" x2="8" y2="9"></line></svg>`;
        }
    }

    const titleEl = document.getElementById('floating-upload-status-title');
    if (titleEl) titleEl.textContent = isUpdate ? 'Updating 1 item' : 'Uploading 1 item';

    const subEl = document.getElementById('floating-upload-overall-sub');
    if (subEl) subEl.textContent = 'Upload running in background';

    const nameEl = document.getElementById('floating-upload-item-name');
    if (nameEl) nameEl.textContent = itemTitle || 'Chapter Details';

    const bytesEl = document.getElementById('floating-upload-bytes');
    if (bytesEl) bytesEl.textContent = 'Preparing upload...';

    const percentEl = document.getElementById('floating-upload-percent');
    if (percentEl) percentEl.textContent = '0%';

    const barEl = document.getElementById('floating-upload-bar');
    if (barEl) barEl.style.width = '0%';
}

function updateFloatingUploadProgress(loaded, total) {
    const pct = total > 0 ? Math.min(99, Math.round((loaded / total) * 100)) : 0;

    const percentEl = document.getElementById('floating-upload-percent');
    if (percentEl) percentEl.textContent = pct + '%';

    const barEl = document.getElementById('floating-upload-bar');
    if (barEl) barEl.style.width = pct + '%';

    const bytesEl = document.getElementById('floating-upload-bytes');
    if (bytesEl) {
        bytesEl.textContent = `${formatBytes(loaded)} of ${formatBytes(total)}`;
    }
}

function completeFloatingUpload(message, targetCourseId) {
    const widget = document.getElementById('floating-upload-widget');
    if (!widget) return;

    widget.classList.remove('uploading', 'failed');
    widget.classList.add('completed');

    const iconWrap = document.getElementById('floating-upload-icon-wrap');
    if (iconWrap) {
        iconWrap.className = 'onedrive-header-icon completed';
        iconWrap.innerHTML = `
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                <polyline points="20 6 9 17 4 12"></polyline>
            </svg>
        `;
    }

    const titleEl = document.getElementById('floating-upload-status-title');
    if (titleEl) titleEl.textContent = '1 item uploaded';

    const subEl = document.getElementById('floating-upload-overall-sub');
    if (subEl) subEl.textContent = 'Complete';

    const percentEl = document.getElementById('floating-upload-percent');
    if (percentEl) percentEl.textContent = '100%';

    const barEl = document.getElementById('floating-upload-bar');
    if (barEl) barEl.style.width = '100%';

    const bytesEl = document.getElementById('floating-upload-bytes');
    if (bytesEl) bytesEl.textContent = 'Upload completed';

    activeChapterUploadXhr = null;

    if (targetCourseId && activeCourseId === targetCourseId) {
        loadCoursePpts(targetCourseId);
    }

    // Auto-dismiss after 6 seconds
    activeChapterUploadDismissTimer = setTimeout(() => {
        hideFloatingUploadWidget();
    }, 6000);
}

function failFloatingUpload(errorMessage) {
    const widget = document.getElementById('floating-upload-widget');
    if (!widget) return;

    widget.classList.remove('uploading', 'completed');
    widget.classList.add('failed');

    const iconWrap = document.getElementById('floating-upload-icon-wrap');
    if (iconWrap) {
        iconWrap.className = 'onedrive-header-icon failed';
        iconWrap.innerHTML = `
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                <circle cx="12" cy="12" r="10"></circle>
                <line x1="12" y1="8" x2="12" y2="12"></line>
                <line x1="12" y1="16" x2="12.01" y2="16"></line>
            </svg>
        `;
    }

    const titleEl = document.getElementById('floating-upload-status-title');
    if (titleEl) titleEl.textContent = 'Upload failed';

    const subEl = document.getElementById('floating-upload-overall-sub');
    if (subEl) subEl.textContent = 'Click to dismiss';

    const bytesEl = document.getElementById('floating-upload-bytes');
    if (bytesEl) bytesEl.textContent = errorMessage || 'Upload encountered an error';

    activeChapterUploadXhr = null;
}

function hideFloatingUploadWidget() {
    const widget = document.getElementById('floating-upload-widget');
    if (widget) {
        widget.style.display = 'none';
        widget.classList.remove('collapsed', 'completed', 'failed');
    }
}

function toggleFloatingUploadCollapse() {
    const widget = document.getElementById('floating-upload-widget');
    if (widget) {
        widget.classList.toggle('collapsed');
    }
}

function dismissOrCancelFloatingUpload() {
    if (activeChapterUploadXhr) {
        if (confirm('Cancel chapter upload in progress?')) {
            try {
                activeChapterUploadXhr.abort();
            } catch (e) {}
            activeChapterUploadXhr = null;
            showToast('Upload canceled', 'warning');
            hideFloatingUploadWidget();
        }
    } else {
        hideFloatingUploadWidget();
    }
}
window.toggleFloatingUploadCollapse = toggleFloatingUploadCollapse;
window.dismissOrCancelFloatingUpload = dismissOrCancelFloatingUpload;

async function submitAddPpt() {
    if (activeChapterUploadXhr) {
        showToast('An upload is currently in progress. Please wait for it to finish.', 'warning');
        return;
    }

    const pptId = normId(document.getElementById('ppt-form-id').value);
    const isUpdate = Boolean(pptId);
    const courseId = normId(document.getElementById('ppt-form-course-id').value);
    const title = document.getElementById('ppt-form-title').value.trim();
    const fileInput = document.getElementById('ppt-form-file');
    const mediaInput = document.getElementById('ppt-form-media-file');
    const submitBtn = document.getElementById('btn-submit-ppt-upload');
    const cancelBtn = document.getElementById('btn-cancel-ppt-upload');
    const btnText = document.getElementById('btn-submit-ppt-text');

    if (!courseId) {
        showToast('Invalid course selection', 'error');
        return;
    }

    const hasPpt = (fileInput && fileInput.files && fileInput.files[0]);
    const hasMedia = (mediaInput && mediaInput.files && mediaInput.files[0]);

    if (!isUpdate && !hasPpt && !hasMedia) {
        showToast('Please attach a file or chapter video/audio', 'error');
        return;
    }

    if (!title) {
        showToast('Chapter Name is required', 'error');
        return;
    }

    // Prepare FormData
    const formData = new FormData();
    if (isUpdate) {
        formData.append('id', pptId);
        formData.append('ppt_id', pptId);
    }
    formData.append('course_id', courseId);
    formData.append('title', title);

    if (hasPpt) {
        formData.append('file', fileInput.files[0]);
    }

    if (hasMedia) {
        const mediaFile = mediaInput.files[0];
        const mExt = mediaFile.name.split('.').pop().toLowerCase();
        const allowedMedia = ['mp4', 'webm', 'mov', 'mkv', 'mp3', 'wav', 'm4a', 'aac', 'ogg', 'flac'];
        if (!allowedMedia.includes(mExt)) {
            showToast('Invalid media format. Supported formats: .mp4, .webm, .mov, .mkv, .mp3, .wav, .m4a', 'error');
            return;
        }
        formData.append('media_file', mediaFile);
    }

    const slidesInp = document.getElementById('ppt-form-slides');
    if (slidesInp && slidesInp.value.trim()) {
        formData.append('slide_count', slidesInp.value.trim());
    }

    const xhr = new XMLHttpRequest();
    xhr.open('POST', isUpdate ? '/api/course-ppts/update' : '/api/course-ppts/upload', true);
    const pptUploadToken = csrfToken || sessionStorage.getItem('ek_csrf_token') || '';
    if (pptUploadToken) {
        xhr.setRequestHeader('X-CSRF-Token', pptUploadToken);
    }

    activeChapterUploadXhr = xhr;

    // Launch Microsoft OneDrive-style floating upload progress indicator at bottom-right
    showFloatingUploadWidget(title, isUpdate, hasMedia);

    // Close the popup modal so the user can freely continue working in LMS
    closeModal('modal-add-ppt');
    showToast(`Uploading "${title}" in background...`, 'info');

    if (submitBtn) submitBtn.disabled = false;
    if (cancelBtn) cancelBtn.disabled = false;
    if (btnText) btnText.textContent = 'Submit';

    xhr.upload.onprogress = (e) => {
        if (e.lengthComputable) {
            updateFloatingUploadProgress(e.loaded, e.total);
        }
    };

    xhr.onload = () => {
        let resp = null;
        try {
            resp = JSON.parse(xhr.responseText);
        } catch (e) {
            resp = null;
        }

        if (xhr.status >= 200 && xhr.status < 300 && resp && resp.status === 'success') {
            completeFloatingUpload(resp.message, courseId);
            showToast(resp.message || (isUpdate ? 'Chapter updated successfully' : 'Chapter uploaded successfully'), 'success');
        } else {
            const err = (resp && resp.message) ? resp.message : ((isUpdate ? 'Update' : 'Upload') + ' failed (HTTP ' + xhr.status + ')');
            failFloatingUpload(err);
            showToast(err, 'error');
        }
    };

    xhr.onerror = () => {
        const err = 'Network or connection error during ' + (isUpdate ? 'update' : 'upload');
        failFloatingUpload(err);
        showToast(err, 'error');
    };

    xhr.send(formData);
}

function toggleDownloadDropdown(pptId, event) {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    const currentDropdown = document.getElementById(`download-dropdown-${pptId}`);
    const isOpen = currentDropdown && currentDropdown.style.display !== 'none';

    // Close any other open download dropdowns
    document.querySelectorAll('.download-dropdown-menu').forEach(el => {
        el.style.display = 'none';
    });

    if (currentDropdown && !isOpen) {
        currentDropdown.style.display = 'block';
    }
}
window.toggleDownloadDropdown = toggleDownloadDropdown;

function downloadCourseAsset(pptId, type, event, hasAsset = true) {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    if (currentUser && currentUser.role === 'student') {
        return;
    }
    // Close dropdown
    document.querySelectorAll('.download-dropdown-menu').forEach(el => {
        el.style.display = 'none';
    });

    if (type === 'video' && !hasAsset) {
        showToast('No video lecture is attached to this chapter', 'warning');
        return;
    }
    if ((type === 'file' || type === 'ppt') && !hasAsset) {
        showToast('No file is attached to this chapter', 'warning');
        return;
    }

    const downloadUrl = `/api/course-ppts/${pptId}/download?type=${encodeURIComponent(type)}`;
    const link = document.createElement('a');
    link.href = downloadUrl;
    link.setAttribute('download', '');
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);

    const labels = {
        'ppt': 'attached file',
        'file': 'attached file',
        'video': 'lecture video',
        'all': 'all attachments bundle'
    };
    showToast(`Downloading ${labels[type] || 'file'}...`, 'info');
}
window.downloadCourseAsset = downloadCourseAsset;

function downloadCoursePpt(pptId) {
    downloadCourseAsset(pptId, 'ppt');
}
window.downloadCoursePpt = downloadCoursePpt;

// Global click handler to close download dropdowns when clicking outside
if (!window._downloadDropdownCloseBound) {
    window._downloadDropdownCloseBound = true;
    document.addEventListener('click', (e) => {
        if (!e.target.closest('.download-dropdown-wrap')) {
            document.querySelectorAll('.download-dropdown-menu').forEach(el => {
                el.style.display = 'none';
            });
        }
    });
}

function toggleDeleteChapterConfirmButton() {
    const chk = document.getElementById('delete-ppt-confirm-checkbox');
    const btn = document.getElementById('btn-confirm-delete-ppt');
    if (!btn) return;
    const isChecked = !!(chk && chk.checked);
    btn.disabled = !isChecked;
    btn.style.opacity = isChecked ? '1' : '0.5';
    btn.style.cursor = isChecked ? 'pointer' : 'not-allowed';
}
window.toggleDeleteChapterConfirmButton = toggleDeleteChapterConfirmButton;

function showDeleteChaptersConfirmModal(ids, singleTitle = '') {
    const cleanIds = ids.map(id => normId(id)).filter(id => Boolean(id));
    if (cleanIds.length === 0) return;

    document.getElementById('delete-ppt-id').value = cleanIds.length === 1 ? String(cleanIds[0]) : '';
    const idsEl = document.getElementById('delete-ppt-ids');
    if (idsEl) idsEl.value = cleanIds.join(',');

    const msgEl = document.getElementById('delete-ppt-message');
    if (msgEl) {
        if (cleanIds.length === 1) {
            const chapter = (currentLoadedPpts || []).find(p => normId(p.id) === cleanIds[0]);
            const resolvedTitle = singleTitle || (chapter ? chapter.title : 'this chapter');
            msgEl.innerHTML = `Are you sure you want to permanently delete the chapter <strong id="delete-ppt-title-display" style="color: var(--gold-light); word-break: break-all;">"${esc(resolvedTitle)}"</strong> from this course?`;
        } else {
            msgEl.innerHTML = `Are you sure you want to permanently delete the <strong>${cleanIds.length} selected chapters</strong> from this course?`;
        }
    }

    const chk = document.getElementById('delete-ppt-confirm-checkbox');
    if (chk) chk.checked = false;
    toggleDeleteChapterConfirmButton();

    document.getElementById('modal-delete-ppt-confirm').classList.add('visible');
}

function openDeletePptModal(pptId, pptTitle) {
    showDeleteChaptersConfirmModal([pptId], pptTitle);
}
window.openDeletePptModal = openDeletePptModal;

function openDeleteSelectedChaptersModal() {
    const ids = Array.from(selectedChapterIds);
    if (ids.length === 0) {
        showToast('Please select at least one chapter checkbox to delete', 'warning');
        return;
    }
    showDeleteChaptersConfirmModal(ids);
}
window.openDeleteSelectedChaptersModal = openDeleteSelectedChaptersModal;

async function submitDeletePpt() {
    const idsRaw = (document.getElementById('delete-ppt-ids')?.value || '').trim();
    const singleId = normId(document.getElementById('delete-ppt-id')?.value);
    const idsToDelete = idsRaw
        ? idsRaw.split(',').map(v => normId(v.trim())).filter(Boolean)
        : (singleId ? [singleId] : []);
    if (idsToDelete.length === 0) return;

    const chk = document.getElementById('delete-ppt-confirm-checkbox');
    if (chk && !chk.checked) {
        showToast('Please check the confirmation checkbox to proceed', 'warning');
        return;
    }

    const btn = document.getElementById('btn-confirm-delete-ppt');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = 'Deleting...';
    }

    let deletedCount = 0;
    let lastErr = '';
    try {
        for (const id of idsToDelete) {
            const res = await fetch(`/api/course-ppts/${id}/delete`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id })
            });
            const data = await res.json();
            if (data.status === 'success') {
                deletedCount++;
                selectedChapterIds.delete(id);
                if (activePlayingPptId === id) {
                    closeClassroomVideo();
                }
            } else {
                lastErr = data.message || 'Failed to delete chapter';
            }
        }

        if (deletedCount > 0) {
            showToast(deletedCount === 1 ? 'Chapter deleted successfully' : `${deletedCount} chapters deleted successfully`, 'success');
            closeModal('modal-delete-ppt-confirm');
            updateClassroomDeleteButtonState();
            if (activeCourseId) {
                loadCoursePpts(activeCourseId);
            }
        } else {
            showToast(lastErr || 'Failed to delete chapter', 'error');
        }
    } catch (err) {
        showToast('Connection error while deleting chapter', 'error');
    } finally {
        if (btn) {
            btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg><span>Delete</span>';
            toggleDeleteChapterConfirmButton();
        }
    }
}

// ============================================================
// USERS (Institute Admin)
// ============================================================
let usersCurrentPage = 1;
const usersPageSize = 20;
let usersFilterRoles = new Set();
let usersFilterStatuses = new Set();
let usersFilterAcademicYears = new Set();
let usersSearchUsername = '';
let usersSortField = null; // 'username' | 'name' | 'dob' | null
let usersSortDir = 'asc';
const selectedUserIds = new Set();

function changeUsersPage(newPage) {
    usersCurrentPage = newPage;
    renderUsers(allUsers);
}
window.changeUsersPage = changeUsersPage;

function closeUsersFilterDropdown() {
    const menu = document.getElementById('users-unified-filter-menu');
    const btn = document.getElementById('users-unified-filter-btn');
    if (menu) menu.style.display = 'none';
    if (btn) {
        btn.classList.remove('open');
        btn.setAttribute('aria-expanded', 'false');
    }
}
window.closeUsersFilterDropdown = closeUsersFilterDropdown;

function toggleUsersFilterDropdown(e) {
    if (e) e.stopPropagation();
    const menu = document.getElementById('users-unified-filter-menu');
    const btn = document.getElementById('users-unified-filter-btn');
    if (!menu || !btn) return;
    const isOpen = menu.style.display === 'block';
    if (isOpen) {
        closeUsersFilterDropdown();
    } else {
        menu.style.display = 'block';
        btn.classList.add('open');
        btn.setAttribute('aria-expanded', 'true');
    }
}
window.toggleUsersFilterDropdown = toggleUsersFilterDropdown;

function getCheckedUsersFilterValues() {
    const roles = Array.from(document.querySelectorAll('.users-filter-chk-role:checked')).map(cb => cb.value);
    const statuses = Array.from(document.querySelectorAll('.users-filter-chk-status:checked')).map(cb => cb.value);
    const ays = Array.from(document.querySelectorAll('.users-filter-chk-ay:checked')).map(cb => cb.value);
    return { roles, statuses, ays };
}

function updateUsersUnifiedFilterLabel() {
    const labelEl = document.getElementById('users-unified-filter-label');
    const btnEl = document.getElementById('users-unified-filter-btn');
    if (!labelEl) return;
    const { roles, statuses, ays } = getCheckedUsersFilterValues();
    const roleLabelMap = { student: 'Student Officer', courseadmin: 'Course Admin', instituteadmin: 'Institute Admin' };
    const statusLabelMap = { '0': 'Active', '1': 'Deactive' };

    const selectedNames = [
        ...roles.map(r => roleLabelMap[r] || r),
        ...statuses.map(s => statusLabelMap[s] || s),
        ...ays
    ];
    if (selectedNames.length === 0) {
        labelEl.textContent = 'Advance';
        if (btnEl) btnEl.removeAttribute('title');
    } else if (selectedNames.length <= 2) {
        labelEl.textContent = `Advance: ${selectedNames.join(', ')}`;
        if (btnEl) btnEl.title = selectedNames.join(', ');
    } else {
        labelEl.textContent = `Advance (${selectedNames.length})`;
        if (btnEl) btnEl.title = selectedNames.join(', ');
    }
}

function onUsersFilterCheckboxChange() {
    applyUsersFilter(false);
}
window.onUsersFilterCheckboxChange = onUsersFilterCheckboxChange;

document.addEventListener('click', (e) => {
    const wrap = document.getElementById('users-unified-filter-wrapper');
    if (wrap && !wrap.contains(e.target)) {
        closeUsersFilterDropdown();
    }
});

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        closeUsersFilterDropdown();
    }
});

function applyUsersFilter(shouldClose = true) {
    const { roles, statuses, ays } = getCheckedUsersFilterValues();

    usersFilterRoles = new Set(roles);
    usersFilterStatuses = new Set(statuses);
    usersFilterAcademicYears = new Set(ays.map(y => y.trim().toLowerCase()));
    usersCurrentPage = 1;

    if (shouldClose) closeUsersFilterDropdown();
    updateUsersUnifiedFilterLabel();

    const rmBtn = document.getElementById('btn-remove-users-filters');
    if (rmBtn) {
        const hasFilter = (usersFilterRoles.size > 0 || usersFilterStatuses.size > 0 || usersFilterAcademicYears.size > 0 || usersSearchUsername.length > 0);
        rmBtn.style.display = hasFilter ? 'inline-block' : 'none';
    }
    renderUsers(allUsers);
}
window.applyUsersFilter = applyUsersFilter;

function toggleUsersSearchBox() {
    const wrap = document.getElementById('users-username-search-wrap');
    const input = document.getElementById('users-username-search-input');
    if (!wrap) return;
    const isHidden = wrap.style.display === 'none' || !wrap.style.display;
    if (isHidden) {
        wrap.style.display = 'inline-flex';
        if (input) setTimeout(() => input.focus(), 10);
    } else if (!usersSearchUsername) {
        wrap.style.display = 'none';
    } else if (input) {
        input.focus();
    }
}
window.toggleUsersSearchBox = toggleUsersSearchBox;

function onUsersUsernameSearchInput(val) {
    usersSearchUsername = String(val || '').trim();
    usersCurrentPage = 1;
    const clearBtn = document.getElementById('btn-clear-users-search');
    if (clearBtn) clearBtn.style.display = usersSearchUsername ? 'inline-block' : 'none';
    const rmBtn = document.getElementById('btn-remove-users-filters');
    if (rmBtn) {
        const hasFilter = (usersFilterRoles.size > 0 || usersFilterStatuses.size > 0 || usersFilterAcademicYears.size > 0 || usersSearchUsername.length > 0);
        rmBtn.style.display = hasFilter ? 'inline-block' : 'none';
    }
    renderUsers(allUsers);
}
window.onUsersUsernameSearchInput = onUsersUsernameSearchInput;

function clearUsersUsernameSearch(keepOpen = true) {
    usersSearchUsername = '';
    usersCurrentPage = 1;
    const input = document.getElementById('users-username-search-input');
    if (input) {
        input.value = '';
        if (keepOpen) input.focus();
    }
    const clearBtn = document.getElementById('btn-clear-users-search');
    if (clearBtn) clearBtn.style.display = 'none';
    if (!keepOpen) {
        const wrap = document.getElementById('users-username-search-wrap');
        if (wrap) wrap.style.display = 'none';
    }
    const rmBtn = document.getElementById('btn-remove-users-filters');
    if (rmBtn) {
        const hasFilter = (usersFilterRoles.size > 0 || usersFilterStatuses.size > 0 || usersFilterAcademicYears.size > 0);
        rmBtn.style.display = hasFilter ? 'inline-block' : 'none';
    }
    renderUsers(allUsers);
}
window.clearUsersUsernameSearch = clearUsersUsernameSearch;

function resetUsersFilter() {
    document.querySelectorAll('.users-filter-chk-role, .users-filter-chk-status, .users-filter-chk-ay').forEach(cb => {
        cb.checked = false;
    });

    usersFilterRoles = new Set();
    usersFilterStatuses = new Set();
    usersFilterAcademicYears = new Set();
    usersSearchUsername = '';
    usersCurrentPage = 1;

    const searchInput = document.getElementById('users-username-search-input');
    if (searchInput) searchInput.value = '';
    const clearBtn = document.getElementById('btn-clear-users-search');
    if (clearBtn) clearBtn.style.display = 'none';
    const searchWrap = document.getElementById('users-username-search-wrap');
    if (searchWrap) searchWrap.style.display = 'none';

    closeUsersFilterDropdown();
    updateUsersUnifiedFilterLabel();

    const rmBtn = document.getElementById('btn-remove-users-filters');
    if (rmBtn) rmBtn.style.display = 'none';

    renderUsers(allUsers);
}
window.resetUsersFilter = resetUsersFilter;

function toggleUsersSort(field) {
    if (usersSortField === field) {
        usersSortDir = (usersSortDir === 'asc') ? 'desc' : 'asc';
    } else {
        usersSortField = field;
        usersSortDir = 'asc';
    }
    usersCurrentPage = 1;
    renderUsers(allUsers);
}
window.toggleUsersSort = toggleUsersSort;

function updateUsersSortHeadersUI() {
    ['username', 'name', 'dob'].forEach(f => {
        const th = document.getElementById(`th-users-sort-${f}`);
        const icon = document.getElementById(`users-sort-icon-${f}`);
        if (th) {
            th.classList.toggle('sort-active', usersSortField === f);
        }
        if (icon) {
            icon.innerHTML = (usersSortField === f)
                ? (usersSortDir === 'asc' ? '&#9650;' : '&#9660;')
                : '&#8645;';
        }
    });
}

function getUserPrimaryRoleKey(u) {
    if (Array.isArray(u.roles) && u.roles.length > 0) {
        const s = String(u.roles[0].shortname || u.roles[0].name || '').toLowerCase();
        if (s === 'instituteadmin' || s.includes('inst')) return 'instituteadmin';
        if (s === 'courseadmin' || s.includes('course')) return 'courseadmin';
        return 'student';
    }
    const r = String(u.role || '').toLowerCase();
    if (r === 'instituteadmin' || r.includes('inst')) return 'instituteadmin';
    if (r === 'courseadmin' || r.includes('course')) return 'courseadmin';
    return 'student';
}

function getFilteredAndSortedUsers(users) {
    let list = Array.isArray(users) ? [...users] : [];

    if (usersSearchUsername) {
        const q = usersSearchUsername.toLowerCase();
        list = list.filter(u => String(u.username || '').toLowerCase().includes(q));
    }
    if (usersFilterRoles.size > 0) {
        list = list.filter(u => usersFilterRoles.has(getUserPrimaryRoleKey(u)));
    }
    if (usersFilterStatuses.size > 0) {
        list = list.filter(u => usersFilterStatuses.has(String(u.suspended == 1 ? '1' : '0')));
    }
    if (usersFilterAcademicYears.size > 0) {
        list = list.filter(u => usersFilterAcademicYears.has(String(u.academic_year || '').trim().toLowerCase()));
    }

    if (usersSortField === 'username') {
        list.sort((a, b) => {
            const cmp = String(a.username || '').localeCompare(String(b.username || ''), undefined, { numeric: true, sensitivity: 'base' });
            return usersSortDir === 'asc' ? cmp : -cmp;
        });
    } else if (usersSortField === 'name') {
        list.sort((a, b) => {
            const na = `${a.firstname || ''} ${a.lastname || ''}`.trim();
            const nb = `${b.firstname || ''} ${b.lastname || ''}`.trim();
            const cmp = na.localeCompare(nb, undefined, { sensitivity: 'base' });
            return usersSortDir === 'asc' ? cmp : -cmp;
        });
    } else if (usersSortField === 'dob') {
        list.sort((a, b) => {
            const da = normalizeDobForInput(a.dob) || '';
            const db = normalizeDobForInput(b.dob) || '';
            if (!da && !db) return 0;
            if (!da) return 1;
            if (!db) return -1;
            const cmp = da.localeCompare(db);
            return usersSortDir === 'asc' ? cmp : -cmp;
        });
    }

    return list;
}

function updateUsersBulkButtonsState() {
    const count = selectedUserIds.size;
    const hasSelection = count > 0;
    const delBtn = document.getElementById('btn-delete-selected-users');
    if (delBtn) {
        const span = delBtn.querySelector('span');
        if (span) span.textContent = hasSelection ? `Delete (${count})` : 'Delete';
        delBtn.disabled = !hasSelection;
        delBtn.classList.toggle('is-idle', !hasSelection);
        delBtn.style.opacity = '';
    }
    const statusBtn = document.getElementById('btn-bulk-status-users');
    if (statusBtn) {
        const span = statusBtn.querySelector('span');
        if (span) span.textContent = hasSelection ? `Update Status (${count})` : 'Update Status';
        statusBtn.disabled = !hasSelection;
        statusBtn.classList.toggle('is-idle', !hasSelection);
        statusBtn.style.opacity = '';
    }
}

function toggleUserCheckbox(userId, checked) {
    const idNum = normId(userId);
    if (checked) {
        selectedUserIds.add(idNum);
    } else {
        selectedUserIds.delete(idNum);
    }
    const selectAll = document.getElementById('users-select-all');
    const rowBoxes = Array.from(document.querySelectorAll('.user-row-checkbox:not(:disabled)'));
    if (selectAll) {
        selectAll.checked = rowBoxes.length > 0 && rowBoxes.every(cb => cb.checked);
    }
    updateUsersBulkButtonsState();
}
window.toggleUserCheckbox = toggleUserCheckbox;

function toggleAllUserCheckboxes(checked) {
    const rowBoxes = document.querySelectorAll('.user-row-checkbox:not(:disabled)');
    rowBoxes.forEach(cb => {
        cb.checked = checked;
        const idNum = normId(cb.value);
        if (checked) {
            selectedUserIds.add(idNum);
        } else {
            selectedUserIds.delete(idNum);
        }
    });
    updateUsersBulkButtonsState();
}
window.toggleAllUserCheckboxes = toggleAllUserCheckboxes;

async function applyBulkUserStatus() {
    const ids = Array.from(selectedUserIds);
    if (ids.length === 0) {
        showToast('Please select at least one user checkbox to update status', 'warning');
        return;
    }
    const sel = document.getElementById('users-bulk-status-select');
    const suspended = sel ? parseInt(sel.value, 10) : 0;
    const statusLabel = suspended === 1 ? 'Deactive' : 'Active';
    const btn = document.getElementById('btn-bulk-status-users');
    if (btn) btn.disabled = true;

    try {
        const res = await fetch('/api/users/bulk-status', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ user_ids: ids, suspended })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast(data.message || `Updated ${ids.length} user(s) to ${statusLabel}`, 'success');
            selectedUserIds.clear();
            await loadUsers();
        } else {
            showToast(data.message || 'Failed to update user status', 'error');
        }
    } catch (e) {
        showToast('Connection error: ' + e.message, 'error');
    } finally {
        if (btn) btn.disabled = false;
        updateUsersBulkButtonsState();
    }
}
window.applyBulkUserStatus = applyBulkUserStatus;

async function loadUsers() {
    try {
        const res = await fetch('/api/users?page=1&limit=200');
        const data = await res.json();
        if (data.status === 'success') {
            let loadedUsers = Array.isArray(data.data) ? data.data : [];
            const totalPagesApi = data.pagination && data.pagination.pages ? parseInt(data.pagination.pages, 10) : 1;
            if (totalPagesApi > 1) {
                for (let p = 2; p <= totalPagesApi; p++) {
                    const pRes = await fetch(`/api/users?page=${p}&limit=200`);
                    const pData = await pRes.json();
                    if (pData.status === 'success' && Array.isArray(pData.data)) {
                        loadedUsers = loadedUsers.concat(pData.data);
                    }
                }
            }
            allUsers = loadedUsers;
            window.allUsers = allUsers;
            await loadAcademicYears();
            renderUsers(allUsers);
        } else {
            showToast(data.message || 'Failed to fetch users', 'error');
        }
    } catch (e) {
        console.warn('Failed to load users:', e);
    }
}

function formatMobileNumber(raw) {
    if (!raw) return '-';
    const str = String(raw).trim();
    if (!str || str === '-') return '-';

    const digits = str.replace(/\D/g, '');
    if (digits.length === 10) {
        return digits;
    }
    if (digits.length === 12 && digits.startsWith('91')) {
        return digits.slice(2, 12);
    }
    if (digits.length === 11 && digits.startsWith('0')) {
        return digits.slice(1, 11);
    }
    return digits ? digits.slice(0, 10) : str;
}

function renderUsers(users) {
    const tbody = document.getElementById('users-table-body');
    const paginationContainer = document.getElementById('users-pagination-container');
    if (!tbody) return;
    tbody.innerHTML = '';

    // Prune stale selected user IDs no longer in allUsers
    const validIds = new Set((allUsers || []).map(u => normId(u.id)));
    Array.from(selectedUserIds).forEach(id => {
        if (!validIds.has(id)) selectedUserIds.delete(id);
    });

    updateUsersSortHeadersUI();

    const filteredUsers = getFilteredAndSortedUsers(users);

    if (!filteredUsers || filteredUsers.length === 0) {
        const selectAll = document.getElementById('users-select-all');
        if (selectAll) selectAll.checked = false;
        updateUsersBulkButtonsState();
        tbody.innerHTML = '<tr><td colspan="11" style="text-align:center; color: var(--text-muted); padding: 1.5rem;">No users found matching the selected criteria.</td></tr>';
        if (paginationContainer) paginationContainer.innerHTML = '';
        return;
    }

    const totalUsers = filteredUsers.length;
    const totalPages = Math.max(1, Math.ceil(totalUsers / usersPageSize));
    if (usersCurrentPage > totalPages) usersCurrentPage = totalPages;
    if (usersCurrentPage < 1) usersCurrentPage = 1;

    const startIndex = (usersCurrentPage - 1) * usersPageSize;
    const endIndex = Math.min(startIndex + usersPageSize, totalUsers);
    const pageUsers = filteredUsers.slice(startIndex, endIndex);

    const eligiblePageUsers = pageUsers.filter(u => {
        const isSelf = currentUser && normId(currentUser.id) === normId(u.id);
        return !(isSelf || u.username === 'siteadmin' || u.username === 'siteadmin');
    });
    const selectAll = document.getElementById('users-select-all');
    if (selectAll) {
        selectAll.checked = eligiblePageUsers.length > 0 && eligiblePageUsers.every(u => selectedUserIds.has(normId(u.id)));
    }
    updateUsersBulkButtonsState();

    pageUsers.forEach(u => {
        let userRolesList = [];
        if (Array.isArray(u.roles) && u.roles.length > 0) {
            userRolesList = u.roles;
        } else if (u.role) {
            userRolesList = [{ shortname: u.role, name: u.role_label || u.role }];
        } else {
            userRolesList = [{ shortname: 'student', name: 'Student Officer' }];
        }

        const roleLabels = userRolesList.map(r => {
            let cls = 'stud';
            let label = r.name || r.shortname || 'Student Officer';
            const s = (r.shortname || r.name || '').toLowerCase();
            if (s === 'instituteadmin' || s.includes('inst')) {
                cls = 'inst';
                label = 'Institute Admin';
            } else if (s === 'courseadmin' || s.includes('course')) {
                cls = 'course';
                label = 'Course Admin';
            } else {
                cls = 'stud';
                label = 'Student Officer';
            }
            return `<span class="role-tag ${cls}">${esc(label)}</span>`;
        }).join(' ');

        const statusTag = u.suspended == 1
            ? `<span class="badge-status-suspended"><span style="display:inline-block; width:6px; height:6px; border-radius:50%; background:#ef4444;"></span>Deactive</span>`
            : `<span class="badge-status-active"><span style="display:inline-block; width:6px; height:6px; border-radius:50%; background:#22c55e;"></span>Active</span>`;

        const uId = normId(u.id);
        const isSelf = currentUser && normId(currentUser.id) === uId;
        const isProtected = isSelf || u.username === 'siteadmin' || uId <= 2;
        const isChecked = !isProtected && selectedUserIds.has(uId);

        const formattedDob = formatDateOnly(u.dob);
        const formattedDoj = formatDateOnly(u.doj);
        const academicYearDisplay = u.academic_year ? esc(u.academic_year) : '-';
        const formattedMobile = formatMobileNumber(u.mobile || u.phone1 || u.phone2);

        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td style="text-align: center;">
                <input type="checkbox" class="chapter-checkbox user-row-checkbox" value="${uId}" ${isChecked ? 'checked' : ''} ${isProtected ? 'disabled title="Protected account"' : `onchange="toggleUserCheckbox('${uId}', this.checked)"`} aria-label="Select user ${esc(u.username)}">
            </td>
            <td><code>${esc(u.username)}</code></td>
            <td style="font-weight: 600;">${esc(u.firstname)} ${esc(u.lastname)}</td>
            <td>${esc(u.email || '-')}</td>
            <td style="white-space: nowrap;">${esc(formattedDob)}</td>
            <td style="white-space: nowrap;">${esc(formattedDoj)}</td>
            <td style="white-space: nowrap;">${academicYearDisplay}</td>
            <td style="font-family: var(--font-mono); font-size: 0.85rem; letter-spacing: 0.3px; white-space: nowrap;">${esc(formattedMobile)}</td>
            <td>${roleLabels}</td>
            <td>${statusTag}</td>
            <td>
                <div style="display: flex; align-items: center; gap: 0.45rem;">
                    <button type="button" class="btn-card btn-table-action btn-edit-user" data-id="${u.id}" style="width: 32px; height: 32px; padding: 0; display: inline-flex; align-items: center; justify-content: center;" title="Edit" aria-label="Edit" onclick="openEditUserModal('${u.id}')">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                    </button>
                </div>
            </td>
        `;
        tbody.appendChild(tr);
    });

    if (paginationContainer) {
        paginationContainer.innerHTML = buildPaginationBarHtml({
            currentPage: usersCurrentPage,
            totalItems: totalUsers,
            pageSize: usersPageSize,
            itemSingular: 'user',
            itemPlural: 'users',
            onPageChangeFn: 'changeUsersPage',
            barClass: 'users-pagination-bar',
            barStyle: 'display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; padding: 0.75rem 1rem; background: var(--bg-card); border: 1px solid var(--border-subtle); border-radius: 10px; flex-wrap: wrap; gap: 0.75rem;'
        });
    }
}

// ============================================================
// USER MANAGEMENT MODAL HANDLERS
// ============================================================
function renderCoursesChecklist(selectedCourseIds = []) {
    const container = document.getElementById('user-form-courses-container');
    if (!container) return;

    if (!courses || courses.length === 0) {
        container.innerHTML = '<span style="color: var(--text-muted); font-size: 0.85rem;">No courses available</span>';
        return;
    }

    const selectedNums = (selectedCourseIds || []).map(id => normId(id));

    container.innerHTML = courses.map(c => {
        const cid = normId(c.id);
        const isChecked = selectedNums.includes(cid) ? 'checked' : '';
        return `
            <label style="display: flex; align-items: center; gap: 0.6rem; padding: 0.35rem 0; font-size: 0.88rem; cursor: pointer; color: var(--text-primary); border-bottom: 1px border-subtle;">
                <input type="checkbox" class="user-course-checkbox" value="${cid}" ${isChecked} style="accent-color: var(--gold-primary); width: 16px; height: 16px; cursor: pointer;">
                <span><strong>${esc(c.shortname)}</strong> — ${esc(c.fullname)}</span>
            </label>
        `;
    }).join('');
}

function toggleUserFormPassword() {
    const passwordInput = document.getElementById('user-form-password');
    const toggleBtn = document.getElementById('btn-toggle-user-password');
    if (!passwordInput || !toggleBtn) return;

    const isPassword = passwordInput.getAttribute('type') === 'password';
    passwordInput.setAttribute('type', isPassword ? 'text' : 'password');

    const eyeShow = toggleBtn.querySelector('.eye-show');
    const eyeHide = toggleBtn.querySelector('.eye-hide');
    if (eyeShow && eyeHide) {
        eyeShow.style.display = isPassword ? 'none' : 'block';
        eyeHide.style.display = isPassword ? 'block' : 'none';
    }
    const label = isPassword ? 'Hide password' : 'Show password';
    toggleBtn.setAttribute('title', label);
    toggleBtn.setAttribute('aria-label', label);
    passwordInput.focus();
}

function resetUserFormPasswordVisibility() {
    const passwordInput = document.getElementById('user-form-password');
    const toggleBtn = document.getElementById('btn-toggle-user-password');
    if (!passwordInput || !toggleBtn) return;
    passwordInput.setAttribute('type', 'password');
    const eyeShow = toggleBtn.querySelector('.eye-show');
    const eyeHide = toggleBtn.querySelector('.eye-hide');
    if (eyeShow && eyeHide) {
        eyeShow.style.display = 'block';
        eyeHide.style.display = 'none';
    }
    toggleBtn.setAttribute('title', 'Show password');
    toggleBtn.setAttribute('aria-label', 'Show password');
}

// VAPT #1: passwords are never derived from the officer's name or date of birth.
// A blank password on "Add User" makes the server issue a random temporary
// password, shown once below; the officer must change it at first login.
let userFormPasswordManuallyEdited = false;

function maybeAutoFillCreateUserPassword() {
    /* intentionally empty: predictable default passwords were removed */
}

function credentialsToCsv(rows) {
    const q = v => '"' + String(v ?? '').replace(/"/g, '""') + '"';
    return ['username,temporary_password', ...rows.map(r => q(r.username) + ',' + q(r.temporary_password))].join('\r\n') + '\r\n';
}

function showOneTimeCredentials(rows, title) {
    if (!Array.isArray(rows) || rows.length === 0) return;
    const overlay = document.createElement('div');
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.55);display:flex;align-items:center;justify-content:center;z-index:100000;';
    const box = document.createElement('div');
    box.style.cssText = 'background:var(--bg-card,#fff);color:var(--text-main,#111);max-width:560px;width:92%;max-height:80vh;overflow:auto;border-radius:12px;padding:1.25rem 1.4rem;box-shadow:0 20px 50px rgba(0,0,0,0.35);';
    const h = document.createElement('h3');
    h.textContent = title || 'Temporary password';
    h.style.cssText = 'margin:0 0 0.5rem;font-size:1.05rem;';
    const note = document.createElement('p');
    note.textContent = 'These temporary passwords are shown only once and are not stored anywhere. Hand them over securely. Each officer must set a new password at first login.';
    note.style.cssText = 'font-size:0.82rem;margin:0 0 0.8rem;color:var(--text-muted,#555);';
    const table = document.createElement('table');
    table.style.cssText = 'width:100%;border-collapse:collapse;font-size:0.85rem;margin-bottom:0.9rem;';
    rows.forEach(r => {
        const tr = document.createElement('tr');
        const tdU = document.createElement('td');
        tdU.textContent = r.username;
        tdU.style.cssText = 'padding:4px 6px;border-bottom:1px solid rgba(128,128,128,0.25);font-weight:600;';
        const tdP = document.createElement('td');
        tdP.textContent = r.temporary_password;
        tdP.style.cssText = 'padding:4px 6px;border-bottom:1px solid rgba(128,128,128,0.25);font-family:monospace;user-select:all;';
        tr.append(tdU, tdP);
        table.appendChild(tr);
    });
    const actions = document.createElement('div');
    actions.style.cssText = 'display:flex;gap:0.5rem;justify-content:flex-end;flex-wrap:wrap;';
    const mkBtn = (label, primary) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.textContent = label;
        b.className = primary ? 'btn btn-primary' : 'btn btn-secondary';
        return b;
    };
    const copyBtn = mkBtn('Copy', false);
    copyBtn.addEventListener('click', async () => {
        const text = rows.map(r => r.username + '\t' + r.temporary_password).join('\n');
        try { await navigator.clipboard.writeText(text); showToast('Copied to clipboard', 'success'); }
        catch (e) { showToast('Copy failed - select the text manually', 'warning'); }
    });
    const dlBtn = mkBtn('Download CSV', false);
    dlBtn.addEventListener('click', () => {
        const blob = new Blob([credentialsToCsv(rows)], { type: 'text/csv;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'temporary_passwords.csv';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    });
    const closeBtn = mkBtn('I have saved them', true);
    closeBtn.addEventListener('click', () => overlay.remove());
    actions.append(copyBtn, dlBtn, closeBtn);
    box.append(h, note, table, actions);
    overlay.appendChild(box);
    document.body.appendChild(overlay);
    closeBtn.focus();
}
window.showOneTimeCredentials = showOneTimeCredentials;

let dobCalViewYear = new Date().getFullYear();
let dobCalViewMonth = new Date().getMonth();
let activeCalendarTarget = 'dob'; // 'dob' | 'doj'

function formatDobIsoToDisplay(iso) {
    const norm = normalizeDobForInput(iso);
    if (!norm) return '';
    const p = norm.split('-');
    return `${p[2]}-${p[1]}-${p[0]}`;
}

function parseDobDisplayToIso(raw) {
    const str = String(raw || '').trim();
    if (!str) return '';
    const dmy = str.match(/^(\d{2})[\/\-](\d{2})[\/\-](\d{4})$/);
    if (!dmy) return '';
    const d = parseInt(dmy[1], 10);
    const m = parseInt(dmy[2], 10);
    const y = parseInt(dmy[3], 10);
    if (y < 1900 || y > 2100 || m < 1 || m > 12 || d < 1 || d > 31) return '';
    const dt = new Date(y, m - 1, d);
    if (dt.getFullYear() !== y || dt.getMonth() !== (m - 1) || dt.getDate() !== d) return '';
    return `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
}

function setUserFormDate(target, val, keepDisplayText = false) {
    const isDoj = (target === 'doj');
    const hiddenEl = document.getElementById(isDoj ? 'user-form-doj' : 'user-form-dob');
    const displayEl = document.getElementById(isDoj ? 'user-form-doj-display' : 'user-form-dob-display');
    const iso = normalizeDobForInput(val);
    if (hiddenEl) hiddenEl.value = iso;
    if (displayEl && !keepDisplayText) {
        displayEl.value = iso ? formatDobIsoToDisplay(iso) : '';
    }
    if (iso) {
        const p = iso.split('-');
        dobCalViewYear = parseInt(p[0], 10);
        dobCalViewMonth = parseInt(p[1], 10) - 1;
    }
    if (!isDoj) {
        maybeAutoFillCreateUserPassword();
    }
}

function setUserFormDob(val, keepDisplayText = false) {
    setUserFormDate('dob', val, keepDisplayText);
}

function setUserFormDoj(val, keepDisplayText = false) {
    setUserFormDate('doj', val, keepDisplayText);
}

function closeDobCalendar() {
    const pop = document.getElementById('dob-calendar-popover');
    if (pop) pop.style.display = 'none';
}

function positionDobCalendar() {
    const pop = document.getElementById('dob-calendar-popover');
    const wrap = document.getElementById(activeCalendarTarget === 'doj' ? 'doj-picker-wrapper' : 'dob-picker-wrapper');
    if (!pop || !wrap || pop.style.display === 'none') return;
    const rect = wrap.getBoundingClientRect();
    const popW = pop.offsetWidth || 276;
    const popH = pop.offsetHeight || 290;
    const left = Math.min(Math.max(8, rect.left), window.innerWidth - popW - 8);
    let top = rect.bottom + 6;
    if (top + popH > window.innerHeight - 10 && (rect.top - popH - 6) >= 10) {
        top = rect.top - popH - 6;
    }
    pop.style.left = `${Math.round(left)}px`;
    pop.style.top = `${Math.round(top)}px`;
}

function renderDobCalendar() {
    const pop = document.getElementById('dob-calendar-popover');
    if (!pop) return;
    const monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const currentYear = new Date().getFullYear();
    const minYear = Math.min(1940, dobCalViewYear);
    const maxYear = Math.max(currentYear + 2, dobCalViewYear);

    const hiddenId = activeCalendarTarget === 'doj' ? 'user-form-doj' : 'user-form-dob';
    const selectedIso = document.getElementById(hiddenId)?.value || '';
    const today = new Date();
    const todayIso = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;

    const firstDay = new Date(dobCalViewYear, dobCalViewMonth, 1).getDay();
    const daysInMonth = new Date(dobCalViewYear, dobCalViewMonth + 1, 0).getDate();
    const prevMonthDays = new Date(dobCalViewYear, dobCalViewMonth, 0).getDate();

    let monthOptions = '';
    monthNames.forEach((mn, idx) => {
        monthOptions += `<option value="${idx}" ${idx === dobCalViewMonth ? 'selected' : ''}>${mn}</option>`;
    });

    let yearOptions = '';
    for (let y = maxYear; y >= minYear; y--) {
        yearOptions += `<option value="${y}" ${y === dobCalViewYear ? 'selected' : ''}>${y}</option>`;
    }

    let cellsHtml = '';
    for (let i = firstDay - 1; i >= 0; i--) {
        const d = prevMonthDays - i;
        const mDate = new Date(dobCalViewYear, dobCalViewMonth - 1, d);
        const iso = `${mDate.getFullYear()}-${String(mDate.getMonth() + 1).padStart(2, '0')}-${String(mDate.getDate()).padStart(2, '0')}`;
        cellsHtml += `<button type="button" class="dob-cal-day other-month ${iso === selectedIso ? 'selected' : ''}" onclick="selectDobCalendarDate('${iso}')">${d}</button>`;
    }
    for (let d = 1; d <= daysInMonth; d++) {
        const iso = `${dobCalViewYear}-${String(dobCalViewMonth + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
        const cls = ['dob-cal-day'];
        if (iso === todayIso) cls.push('today');
        if (iso === selectedIso) cls.push('selected');
        cellsHtml += `<button type="button" class="${cls.join(' ')}" onclick="selectDobCalendarDate('${iso}')">${d}</button>`;
    }
    const totalCells = firstDay + daysInMonth;
    const trailing = (7 - (totalCells % 7)) % 7;
    for (let d = 1; d <= trailing; d++) {
        const mDate = new Date(dobCalViewYear, dobCalViewMonth + 1, d);
        const iso = `${mDate.getFullYear()}-${String(mDate.getMonth() + 1).padStart(2, '0')}-${String(mDate.getDate()).padStart(2, '0')}`;
        cellsHtml += `<button type="button" class="dob-cal-day other-month ${iso === selectedIso ? 'selected' : ''}" onclick="selectDobCalendarDate('${iso}')">${d}</button>`;
    }

    pop.innerHTML = `
        <div class="dob-cal-header">
            <div class="dob-cal-selects">
                <select class="dob-cal-select" aria-label="Month" onchange="changeDobCalendarMonthYear(this.value, null)">${monthOptions}</select>
                <select class="dob-cal-select" aria-label="Year" onchange="changeDobCalendarMonthYear(null, this.value)">${yearOptions}</select>
            </div>
            <div class="dob-cal-nav-group">
                <button type="button" class="dob-cal-nav-btn" onclick="stepDobCalendarMonth(-1)" title="Previous Month" aria-label="Previous Month">&#8249;</button>
                <button type="button" class="dob-cal-nav-btn" onclick="stepDobCalendarMonth(1)" title="Next Month" aria-label="Next Month">&#8250;</button>
            </div>
        </div>
        <div class="dob-cal-weekdays">
            <span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
        </div>
        <div class="dob-cal-days">${cellsHtml}</div>
        <div class="dob-cal-footer">
            <button type="button" class="dob-cal-action-btn" onclick="clearDobCalendarDate()">Clear</button>
            <button type="button" class="dob-cal-action-btn" onclick="selectDobCalendarDate('${todayIso}')">Today</button>
        </div>
    `;
    positionDobCalendar();
}

function toggleDobCalendar(e, target = 'dob') {
    if (e) e.stopPropagation();
    const pop = document.getElementById('dob-calendar-popover');
    if (!pop) return;
    if (pop.style.display === 'block' && activeCalendarTarget === target) {
        closeDobCalendar();
        return;
    }
    activeCalendarTarget = (target === 'doj') ? 'doj' : 'dob';
    const hiddenId = activeCalendarTarget === 'doj' ? 'user-form-doj' : 'user-form-dob';
    const curIso = document.getElementById(hiddenId)?.value || '';
    if (curIso) {
        const p = curIso.split('-');
        dobCalViewYear = parseInt(p[0], 10);
        dobCalViewMonth = parseInt(p[1], 10) - 1;
    } else if (activeCalendarTarget === 'doj') {
        const now = new Date();
        dobCalViewYear = now.getFullYear();
        dobCalViewMonth = now.getMonth();
    } else {
        dobCalViewYear = 1995;
        dobCalViewMonth = 0;
    }
    pop.style.display = 'block';
    renderDobCalendar();
}
window.toggleDobCalendar = toggleDobCalendar;

function stepDobCalendarMonth(delta) {
    const dt = new Date(dobCalViewYear, dobCalViewMonth + delta, 1);
    dobCalViewYear = dt.getFullYear();
    dobCalViewMonth = dt.getMonth();
    renderDobCalendar();
}
window.stepDobCalendarMonth = stepDobCalendarMonth;

function changeDobCalendarMonthYear(mVal, yVal) {
    if (mVal !== null && mVal !== undefined) dobCalViewMonth = parseInt(mVal, 10);
    if (yVal !== null && yVal !== undefined) dobCalViewYear = parseInt(yVal, 10);
    renderDobCalendar();
}
window.changeDobCalendarMonthYear = changeDobCalendarMonthYear;

function selectDobCalendarDate(iso) {
    setUserFormDate(activeCalendarTarget, iso);
    closeDobCalendar();
}
window.selectDobCalendarDate = selectDobCalendarDate;

function clearDobCalendarDate() {
    setUserFormDate(activeCalendarTarget, '');
    closeDobCalendar();
}
window.clearDobCalendarDate = clearDobCalendarDate;

function bindDateInputMask(target, displayId, hiddenId) {
    const el = document.getElementById(displayId);
    if (!el) return;
    el.addEventListener('input', (e) => {
        const rawDigits = e.target.value.replace(/\D/g, '').slice(0, 8);
        let dd = rawDigits.slice(0, 2);
        let mm = rawDigits.slice(2, 4);
        const yyyy = rawDigits.slice(4, 8);

        if (dd.length === 2) {
            const dNum = parseInt(dd, 10);
            if (dNum > 31) dd = '31';
            else if (dNum === 0) dd = '01';
        }
        if (mm.length === 2) {
            const mNum = parseInt(mm, 10);
            if (mNum > 12) mm = '12';
            else if (mNum === 0) mm = '01';
        }

        let formatted = dd;
        if (rawDigits.length > 2) {
            formatted += '-' + mm;
        }
        if (rawDigits.length > 4) {
            formatted += '-' + yyyy;
        }
        if (e.target.value !== formatted) {
            e.target.value = formatted;
        }
        const parsedIso = parseDobDisplayToIso(formatted);
        if (parsedIso) {
            setUserFormDate(target, parsedIso, true);
            const pop = document.getElementById('dob-calendar-popover');
            if (pop && pop.style.display === 'block' && activeCalendarTarget === target) renderDobCalendar();
        } else {
            const hiddenEl = document.getElementById(hiddenId);
            if (hiddenEl) hiddenEl.value = '';
        }
    });
    el.addEventListener('blur', (e) => {
        const val = e.target.value.trim();
        if (!val) {
            setUserFormDate(target, '');
        } else {
            const iso = parseDobDisplayToIso(val);
            if (iso) setUserFormDate(target, iso);
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    const fnEl = document.getElementById('user-form-firstname');
    const pwdEl = document.getElementById('user-form-password');
    const userModalBox = document.querySelector('#modal-user-form .modal-box');

    if (fnEl) fnEl.addEventListener('input', maybeAutoFillCreateUserPassword);
    bindDateInputMask('dob', 'user-form-dob-display', 'user-form-dob');
    bindDateInputMask('doj', 'user-form-doj-display', 'user-form-doj');
    if (pwdEl) {
        pwdEl.addEventListener('input', () => {
            userFormPasswordManuallyEdited = (pwdEl.value.trim().length > 0);
        });
    }
    if (userModalBox) {
        userModalBox.addEventListener('scroll', () => {
            closeDobCalendar();
            closeFieldInfoPopover();
        });
    }
    document.addEventListener('click', (e) => {
        const pop = document.getElementById('dob-calendar-popover');
        const dobWrap = document.getElementById('dob-picker-wrapper');
        const dojWrap = document.getElementById('doj-picker-wrapper');
        if (pop && pop.style.display === 'block' && !pop.contains(e.target) && (!dobWrap || !dobWrap.contains(e.target)) && (!dojWrap || !dojWrap.contains(e.target))) {
            closeDobCalendar();
        }
        const infoPop = document.getElementById('field-info-popover');
        const infoBtn = e.target.closest ? e.target.closest('.field-info-btn') : null;
        if (!infoBtn && infoPop && infoPop.style.display === 'block' && !infoPop.contains(e.target)) {
            closeFieldInfoPopover();
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            closeDobCalendar();
            closeFieldInfoPopover();
        }
    });
    window.addEventListener('resize', () => {
        positionDobCalendar();
        closeFieldInfoPopover();
    });
    initFieldInfoButtons();
});

let activeFieldInfoBtn = null;
let activeFieldInfoPinned = false;

function closeFieldInfoPopover() {
    const pop = document.getElementById('field-info-popover');
    if (pop) {
        pop.style.display = 'none';
        pop.classList.remove('is-invalid', 'is-valid');
    }
    if (activeFieldInfoBtn) {
        activeFieldInfoBtn.classList.remove('active');
    }
    activeFieldInfoBtn = null;
    activeFieldInfoPinned = false;
}
window.closeFieldInfoPopover = closeFieldInfoPopover;

function showFieldInfoPopover(btn, pinned = false) {
    const pop = document.getElementById('field-info-popover');
    if (!pop || !btn) return;
    const title = btn.getAttribute('data-info-title') || '';
    const msg = btn.getAttribute('data-info') || '';
    if (!msg) return;

    if (activeFieldInfoBtn && activeFieldInfoBtn !== btn) {
        activeFieldInfoBtn.classList.remove('active');
    }
    activeFieldInfoBtn = btn;
    activeFieldInfoPinned = !!pinned;
    btn.classList.add('active');

    pop.classList.toggle('is-invalid', btn.classList.contains('is-invalid'));
    pop.classList.toggle('is-valid', btn.classList.contains('is-valid'));
    pop.innerHTML = (title ? `<div class="field-info-popover-title">${esc(title)}</div>` : '') +
        `<div>${esc(msg)}</div>`;
    pop.style.display = 'block';

    const rect = btn.getBoundingClientRect();
    const popW = pop.offsetWidth || 260;
    const popH = pop.offsetHeight || 90;
    const left = Math.min(Math.max(10, rect.left - 8), window.innerWidth - popW - 10);
    let top = rect.bottom + 8;
    if (top + popH > window.innerHeight - 10 && (rect.top - popH - 8) >= 10) {
        top = rect.top - popH - 8;
    }
    pop.style.left = `${Math.round(left)}px`;
    pop.style.top = `${Math.round(top)}px`;
}

function initFieldInfoButtons() {
    document.querySelectorAll('.field-info-btn').forEach(btn => {
        btn.tabIndex = -1;
        if (btn.dataset.boundInfo) return;
        btn.dataset.boundInfo = '1';
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            if (activeFieldInfoBtn === btn && activeFieldInfoPinned) {
                closeFieldInfoPopover();
            } else {
                showFieldInfoPopover(btn, true);
            }
        });
        btn.addEventListener('mouseenter', () => {
            if (!activeFieldInfoPinned) {
                showFieldInfoPopover(btn, false);
            }
        });
        btn.addEventListener('mouseleave', () => {
            if (!activeFieldInfoPinned && activeFieldInfoBtn === btn) {
                closeFieldInfoPopover();
            }
        });
        btn.addEventListener('focus', () => {
            if (!activeFieldInfoPinned) {
                showFieldInfoPopover(btn, false);
            }
        });
        btn.addEventListener('blur', () => {
            if (!activeFieldInfoPinned && activeFieldInfoBtn === btn) {
                closeFieldInfoPopover();
            }
        });
    });
}

const userFieldInfoTimers = {};
const USER_FIELD_INFO_MAP = {
    password: 'user-info-btn-password',
    email: 'user-info-btn-email',
    phone: 'user-info-btn-phone'
};

function clearUserFieldInfoTimer(fieldKey) {
    if (userFieldInfoTimers[fieldKey]) {
        clearTimeout(userFieldInfoTimers[fieldKey].fade);
        clearTimeout(userFieldInfoTimers[fieldKey].hide);
        delete userFieldInfoTimers[fieldKey];
    }
}

function setUserFieldInfoState(fieldKey, state, message) {
    const btnId = USER_FIELD_INFO_MAP[fieldKey];
    const btn = btnId ? document.getElementById(btnId) : null;
    if (!btn) return;

    clearUserFieldInfoTimer(fieldKey);
    btn.classList.remove('is-invalid', 'is-valid', 'is-fading', 'is-hidden');
    if (message) {
        btn.setAttribute('data-info', message);
    }

    if (state === 'invalid') {
        btn.classList.add('is-invalid');
        if (btn.classList.contains('active') && typeof showFieldInfoPopover === 'function') {
            showFieldInfoPopover(btn, activeFieldInfoPinned);
        }
        return;
    }

    if (state === 'valid') {
        btn.classList.add('is-valid');
        if (btn.classList.contains('active') && typeof showFieldInfoPopover === 'function') {
            showFieldInfoPopover(btn, activeFieldInfoPinned);
        }
        const fadeTimer = setTimeout(() => {
            btn.classList.add('is-fading');
            if (btn.classList.contains('active') && typeof closeFieldInfoPopover === 'function') {
                closeFieldInfoPopover();
            }
        }, 1000);
        const hideTimer = setTimeout(() => {
            btn.classList.add('is-hidden');
        }, 1350);
        userFieldInfoTimers[fieldKey] = { fade: fadeTimer, hide: hideTimer };
        return;
    }

    if (btn.classList.contains('active') && typeof showFieldInfoPopover === 'function') {
        showFieldInfoPopover(btn, activeFieldInfoPinned);
    }
}

function validateUserFieldInfoButton(fieldKey) {
    const editUserId = normId(document.getElementById('user-form-id')?.value);

    if (fieldKey === 'password') {
        const val = document.getElementById('user-form-password')?.value || '';
        if (!val) {
            setUserFieldInfoState('password', 'neutral', 'Leave blank to generate a secure temporary password. If typed: 8+ characters with upper-case, lower-case, number and symbol, and no name, username or date of birth.');
            return;
        }
        const isStrong = val.length >= 8 &&
            /[A-Z]/.test(val) &&
            /[a-z]/.test(val) &&
            /[0-9]/.test(val) &&
            /[^a-zA-Z0-9]/.test(val);
        setUserFieldInfoState(
            'password',
            isStrong ? 'valid' : 'invalid',
            isStrong ? 'Valid password.' : 'Leave blank to generate a secure temporary password. If typed: 8+ characters with upper-case, lower-case, number and symbol, and no name, username or date of birth.'
        );
        return;
    }

    if (fieldKey === 'email') {
        const val = (document.getElementById('user-form-email')?.value || '').trim().toLowerCase();
        if (!val) {
            setUserFieldInfoState('email', 'neutral', "Email must contain '@' and a valid domain");
            return;
        }
        const isSyntaxOk = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val);
        const isDup = (allUsers || []).some(u =>
            normId(u.id) !== editUserId &&
            String(u.email || '').trim().toLowerCase() === val
        );
        if (!isSyntaxOk) {
            setUserFieldInfoState('email', 'invalid', "Email must contain '@' and a valid domain");
        } else if (isDup) {
            setUserFieldInfoState('email', 'invalid', 'This email is already registered.');
        } else {
            setUserFieldInfoState('email', 'valid', 'Valid email address.');
        }
        return;
    }

    if (fieldKey === 'phone') {
        const val = (document.getElementById('user-form-phone')?.value || '').trim();
        if (!val) {
            setUserFieldInfoState('phone', 'neutral', 'Enter Valid 10 digit mobile number');
            return;
        }
        const isTenDigits = /^\d{10}$/.test(val);
        const isDup = (allUsers || []).some(u =>
            normId(u.id) !== editUserId &&
            formatMobileNumber(u.mobile || u.phone1 || u.phone2) === val
        );
        if (!isTenDigits) {
            setUserFieldInfoState('phone', 'invalid', 'Enter Valid 10 digit mobile number');
        } else if (isDup) {
            setUserFieldInfoState('phone', 'invalid', 'This mobile number is already registered.');
        } else {
            setUserFieldInfoState('phone', 'valid', 'Valid 10-digit mobile number.');
        }
    }
}

function resetUserFieldInfoButtons() {
    setUserFieldInfoState('password', 'neutral', 'Leave blank to generate a secure temporary password. If typed: 8+ characters with upper-case, lower-case, number and symbol, and no name, username or date of birth.');
    setUserFieldInfoState('email', 'neutral', "Email must contain '@' and a valid domain");
    setUserFieldInfoState('phone', 'neutral', 'Enter Valid 10 digit mobile number');
}

function initUserFormLiveFieldValidation() {
    const bindings = [
        ['user-form-password', 'password'],
        ['user-form-email', 'email'],
        ['user-form-phone', 'phone']
    ];
    bindings.forEach(([inputId, fieldKey]) => {
        const el = document.getElementById(inputId);
        if (!el || el.dataset.liveInfoBound) return;
        el.dataset.liveInfoBound = '1';
        el.addEventListener('input', () => validateUserFieldInfoButton(fieldKey));
        el.addEventListener('blur', () => validateUserFieldInfoButton(fieldKey));
    });
}

function toggleUserCoursesFieldByRole() {
    // Course selection removed from User Management form
}
window.toggleUserCoursesFieldByRole = toggleUserCoursesFieldByRole;

async function openCreateUserModal() {
    resetUserFormPasswordVisibility();
    userFormPasswordManuallyEdited = false;
    document.getElementById('modal-user-title').innerHTML = `
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color: var(--gold-light);"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="8.5" cy="7" r="4"></circle><line x1="20" y1="8" x2="20" y2="14"></line><line x1="17" y1="11" x2="23" y2="11"></line></svg>
        Add New User
    `;
    document.getElementById('user-form-id').value = '';
    document.getElementById('user-form-username').value = '';
    document.getElementById('user-form-username').removeAttribute('readonly');
    document.getElementById('user-form-password').value = '';
    const pwdHintCreate = document.getElementById('user-password-label-hint');
    if (pwdHintCreate) pwdHintCreate.textContent = '(required)';
    document.getElementById('user-form-firstname').value = '';
    document.getElementById('user-form-lastname').value = '';
    document.getElementById('user-form-email').value = '';
    document.getElementById('user-form-phone').value = '';
    setUserFormDob('');
    setUserFormDoj('');
    closeDobCalendar();
    document.getElementById('user-form-suspended').value = '0';
    document.getElementById('user-form-role').value = 'student';

    if (!academicYears || academicYears.length === 0) {
        await loadAcademicYears();
    } else {
        populateAcademicYearDropdowns();
    }
    const aySelect = document.getElementById('user-form-academic-year');
    if (aySelect) aySelect.value = '';

    initUserFormLiveFieldValidation();
    resetUserFieldInfoButtons();

    document.getElementById('modal-user-form').classList.add('visible');
}

async function openEditUserModal(userId) {
    resetUserFormPasswordVisibility();
    const user = allUsers.find(u => normId(u.id) === normId(userId));
    if (!user) {
        showToast('User record not found', 'error');
        return;
    }

    document.getElementById('modal-user-title').innerHTML = `
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color: var(--gold-light);"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
        Configure User: ${esc(user.username)}
    `;

    document.getElementById('user-form-id').value = user.id;
    document.getElementById('user-form-username').value = user.username;
    document.getElementById('user-form-username').setAttribute('readonly', 'readonly');
    const currentPass = user.password || '';
    const pwdInput = document.getElementById('user-form-password');
    pwdInput.value = currentPass;
    pwdInput.setAttribute('type', 'password');
    resetUserFormPasswordVisibility();
    if (currentPass && typeof validateUserFormPasswordLive === 'function') {
        validateUserFormPasswordLive(currentPass);
    }
    const pwdHintEdit = document.getElementById('user-password-label-hint');
    if (pwdHintEdit) pwdHintEdit.textContent = '(leave blank or keep current)';
    document.getElementById('user-form-firstname').value = user.firstname || '';
    document.getElementById('user-form-lastname').value = user.lastname || '';
    document.getElementById('user-form-email').value = user.email || '';
    const editPhone = formatMobileNumber(user.mobile || user.phone1 || user.phone2);
    document.getElementById('user-form-phone').value = (editPhone && editPhone !== '-') ? editPhone : '';
    setUserFormDob(user.dob);
    setUserFormDoj(user.doj);
    closeDobCalendar();
    document.getElementById('user-form-suspended').value = user.suspended || '0';

    let primaryRole = user.role || 'student';
    if (user.roles && user.roles.length > 0) {
        const r = user.roles[0].shortname;
        if (['instituteadmin', 'courseadmin', 'student'].includes(r)) {
            primaryRole = r;
        }
    }
    document.getElementById('user-form-role').value = primaryRole;

    if (!academicYears || academicYears.length === 0) {
        await loadAcademicYears();
    } else {
        populateAcademicYearDropdowns();
    }
    const aySelect = document.getElementById('user-form-academic-year');
    if (aySelect) {
        const userAy = String(user.academic_year || '').trim();
        if (userAy && !Array.from(aySelect.options).some(opt => opt.value === userAy)) {
            aySelect.insertAdjacentHTML('beforeend', `<option value="${esc(userAy)}">${esc(userAy)}</option>`);
        }
        aySelect.value = userAy;
    }

    initUserFormLiveFieldValidation();
    resetUserFieldInfoButtons();
    validateUserFieldInfoButton('password');
    validateUserFieldInfoButton('email');
    validateUserFieldInfoButton('phone');

    document.getElementById('modal-user-form').classList.add('visible');
}

function toggleDeleteUserConfirmBtn() {
    const chk = document.getElementById('delete-user-confirm-checkbox');
    const btn = document.getElementById('btn-confirm-delete-user');
    if (!btn) return;
    const isChecked = !!(chk && chk.checked);
    btn.disabled = !isChecked;
    btn.style.opacity = isChecked ? '1' : '0.5';
    btn.style.cursor = isChecked ? 'pointer' : 'not-allowed';
}
window.toggleDeleteUserConfirmBtn = toggleDeleteUserConfirmBtn;

function showDeleteUsersConfirmModal(ids, singleUsername = '', singleFullName = '') {
    const cleanIds = (ids || []).map(id => normId(id)).filter(id => Boolean(id));
    if (cleanIds.length === 0) return;

    document.getElementById('delete-user-id').value = cleanIds.length === 1 ? String(cleanIds[0]) : '';
    const idsEl = document.getElementById('delete-user-ids');
    if (idsEl) idsEl.value = cleanIds.join(',');

    const msgEl = document.getElementById('delete-user-message');
    if (msgEl) {
        if (cleanIds.length === 1) {
            const u = allUsers.find(x => normId(x.id) === cleanIds[0]);
            const uname = singleUsername || (u ? u.username : 'user');
            const fName = singleFullName || (u ? `${u.firstname || ''} ${u.lastname || ''}`.trim() : '');
            const nameStr = fName ? `${fName} (${uname})` : uname;
            msgEl.innerHTML = `Are you sure you want to delete user <strong id="delete-user-display" style="color: var(--text-main); font-family: var(--font-mono);">${esc(nameStr)}</strong>?`;
        } else {
            msgEl.innerHTML = `Are you sure you want to permanently delete the <strong>${cleanIds.length} selected users</strong>?`;
        }
    }
    const chk = document.getElementById('delete-user-confirm-checkbox');
    if (chk) chk.checked = false;
    toggleDeleteUserConfirmBtn();
    document.getElementById('modal-delete-user-confirm').classList.add('visible');
}

function confirmDeleteUser(userId, username, fullName) {
    showDeleteUsersConfirmModal([userId], username, fullName);
}

function openDeleteSelectedUsersModal() {
    const ids = Array.from(selectedUserIds);
    if (ids.length === 0) {
        showToast('Please select at least one user checkbox to delete', 'warning');
        return;
    }
    showDeleteUsersConfirmModal(ids);
}
window.openDeleteSelectedUsersModal = openDeleteSelectedUsersModal;

async function submitDeleteUser() {
    const chk = document.getElementById('delete-user-confirm-checkbox');
    if (!chk || !chk.checked) {
        showToast('Please check the confirmation box before deleting.', 'warning');
        return;
    }

    const idsRaw = (document.getElementById('delete-user-ids')?.value || '').trim();
    const singleId = normId(document.getElementById('delete-user-id')?.value);
    const idsToDelete = idsRaw
        ? idsRaw.split(',').map(v => normId(v.trim())).filter(Boolean)
        : (singleId ? [singleId] : []);

    if (idsToDelete.length === 0) {
        showToast('Invalid user selection', 'error');
        return;
    }

    const btn = document.getElementById('btn-confirm-delete-user');
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Deleting...';
    }

    try {
        let res;
        const tokenMap = {};
        idsToDelete.forEach(id => {
            const uObj = (allUsers || []).find(u => normId(u.id) === id);
            if (uObj && uObj.delete_token) tokenMap[String(id)] = uObj.delete_token;
        });
        if (idsToDelete.length === 1) {
            res = await fetch('/api/users/delete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    user_id: idsToDelete[0],
                    delete_token: tokenMap[String(idsToDelete[0])] || ''
                })
            });
        } else {
            res = await fetch('/api/users/bulk-delete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    user_ids: idsToDelete,
                    delete_tokens: tokenMap
                })
            });
        }
        const data = await res.json();
        if (data.status === 'success') {
            idsToDelete.forEach(id => selectedUserIds.delete(id));
            showToast(data.message || 'User(s) deleted successfully', 'success');
            closeModal('modal-delete-user-confirm');
            await loadUsers();
        } else {
            showToast(data.message || 'Failed to delete user(s)', 'error');
        }
    } catch (e) {
        showToast('Connection error: ' + e.message, 'error');
    } finally {
        if (btn) {
            btn.textContent = 'Delete User';
        }
        toggleDeleteUserConfirmBtn();
    }
}

async function submitUserForm() {
    const userId = document.getElementById('user-form-id').value;
    const isCreate = !userId;

    const username = document.getElementById('user-form-username').value.trim();
    let password = document.getElementById('user-form-password').value;
    const firstname = document.getElementById('user-form-firstname').value.trim();
    const lastname = document.getElementById('user-form-lastname').value.trim();
    const email = document.getElementById('user-form-email').value.trim();
    const rawPhone = document.getElementById('user-form-phone').value.trim();
    const phoneDigits = rawPhone.replace(/\D/g, '');
    if (!/^\d{10}$/.test(phoneDigits)) {
        showToast('Mobile number must be exactly 10 digits', 'error');
        return;
    }
    const phone = phoneDigits;
    const dobDisplayRaw = (document.getElementById('user-form-dob-display')?.value || '').trim();
    const dob = (document.getElementById('user-form-dob')?.value || '').trim() || parseDobDisplayToIso(dobDisplayRaw);
    if (dobDisplayRaw && !dob) {
        showToast('Please enter a valid Date of Birth in DD-MM-YYYY format', 'error');
        return;
    }
    const dojDisplayRaw = (document.getElementById('user-form-doj-display')?.value || '').trim();
    const doj = (document.getElementById('user-form-doj')?.value || '').trim() || parseDobDisplayToIso(dojDisplayRaw);
    if (dojDisplayRaw && !doj) {
        showToast('Please enter a valid Date of Joining in DD-MM-YYYY format', 'error');
        return;
    }
    const suspended = parseInt(document.getElementById('user-form-suspended').value);
    const role = document.getElementById('user-form-role').value;
    const academic_year = (document.getElementById('user-form-academic-year')?.value || '').trim();
    if (!academic_year) {
        showToast('Please select an Academic Year', 'error');
        return;
    }

    if (isCreate) {
        if (!username || !firstname || !lastname || !email) {
            showToast('Username, name, and email are required', 'error');
            return;
        }
    } else {
        if (!firstname || !lastname || !email) {
            showToast('First name, last name, and email are required', 'error');
            return;
        }
    }

    if (firstname.toLowerCase() === lastname.toLowerCase()) {
        showToast("First Name and Last Name cannot contain the same value ('" + firstname + "')", 'error');
        return;
    }

    try {
        let currentUserId = userId;

        if (isCreate) {
            const res = await fetch('/api/users/create', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ username, password, firstname, lastname, email, dob, doj, academic_year, phone, mobile: phone, role, suspended })
            });
            const data = await res.json();
            if (data.status !== 'success') {
                showToast(data.message || 'Failed to create user', 'error');
                return;
            }
            currentUserId = data.data.id;
            if (data.data && data.data.temporary_password) {
                showOneTimeCredentials([{ username: data.data.username, temporary_password: data.data.temporary_password }], 'Temporary password for ' + data.data.username);
            }
        } else {
            const updatePayload = { user_id: currentUserId, firstname, lastname, email, dob, doj, academic_year, phone, mobile: phone, suspended };
            const originalUser = allUsers.find(u => normId(u.id) === normId(currentUserId));
            const isPasswordUnchanged = (originalUser && originalUser.password && password === originalUser.password);
            if (password && password.trim().length > 0 && !isPasswordUnchanged) {
                updatePayload.password = password;
            }
            const res = await fetch('/api/users/update', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(updatePayload)
            });
            const data = await res.json();
            if (data.status !== 'success') {
                showToast(data.message || 'Failed to update user', 'error');
                return;
            }

            // Update Role
            const roleRes = await fetch('/api/users/update-role', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ user_id: currentUserId, role })
            });
            const roleData = await roleRes.json();
            if (roleData.status !== 'success') {
                showToast('User updated but role assignment failed: ' + roleData.message, 'warning');
            }
        }

        showToast(`User ${isCreate ? 'created' : 'updated'} successfully`, 'success');
        closeModal('modal-user-form');
        await Promise.all([loadUsers(), loadCourses()]);
    } catch (e) {
        showToast('Connection error: ' + e.message, 'error');
    }
}

// ============================================================
// COURSE MANAGEMENT (ADD / DELETE) MODAL HANDLERS
// ============================================================
async function openAddCourseModal() {
    document.getElementById('add-course-fullname').value = '';
    document.getElementById('add-course-shortname').value = '';
    document.getElementById('add-course-summary').value = '';
    document.getElementById('add-course-visible').value = '1';

    if (!courseCategories || courseCategories.length === 0) {
        await loadCategories();
    } else {
        populateCategoryDropdowns();
    }
    const catSelect = document.getElementById('add-course-category');
    if (catSelect && catSelect.options.length > 0) {
        if (appliedCoursesFilter && appliedCoursesFilter !== 'all' && catSelect.querySelector(`option[value="${CSS.escape ? CSS.escape(appliedCoursesFilter) : appliedCoursesFilter}"]`)) {
            catSelect.value = appliedCoursesFilter;
        } else {
            catSelect.selectedIndex = 0;
        }
    }

    await loadCourseAdmins();
    const adminSelect = document.getElementById('add-course-admin');
    if (adminSelect) adminSelect.value = '0';

    document.getElementById('modal-add-course').classList.add('visible');
}

async function submitAddCourse() {
    const fullname = document.getElementById('add-course-fullname').value.trim();
    const shortname = document.getElementById('add-course-shortname').value.trim();
    const categoryEl = document.getElementById('add-course-category');
    const category_id = categoryEl ? normId(categoryEl.value) : '';
    const summary = document.getElementById('add-course-summary').value.trim();
    const visible = parseInt(document.getElementById('add-course-visible').value, 10);
    const adminEl = document.getElementById('add-course-admin');
    const course_admin_id = adminEl ? normId(adminEl.value) : '';

    if (!fullname || !shortname) {
        showToast('Course name and short name are required', 'error');
        return;
    }

    try {
        const res = await fetch('/api/courses/create', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ fullname, shortname, category_id, summary, visible, course_admin_id })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast('Course created successfully', 'success');
            closeModal('modal-add-course');
            await loadCourses();
            if (currentUser && currentUser.role === 'instituteadmin' && typeof loadUsers === 'function') {
                loadUsers();
            }
        } else {
            showToast(data.message || 'Failed to create course', 'error');
        }
    } catch (e) {
        showToast('Connection error', 'error');
    }
}

function openDeleteCourseModal(courseId, courseName) {
    document.getElementById('delete-course-id').value = courseId;
    document.getElementById('delete-course-prompt').innerHTML =
        `Are you sure you want to delete course <strong>"${esc(courseName)}"</strong>? This action cannot be undone.`;
    document.getElementById('modal-delete-course-confirm').classList.add('visible');
}

async function submitDeleteCourse() {
    const courseId = normId(document.getElementById('delete-course-id').value);
    if (!courseId) {
        showToast('Invalid course ID', 'error');
        return;
    }

    try {
        const res = await fetch('/api/courses/delete', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ course_id: courseId })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast('Course deleted successfully', 'success');
            closeModal('modal-delete-course-confirm');
            loadCourses();
        } else {
            showToast(data.message || 'Failed to delete course', 'error');
        }
    } catch (e) {
        showToast('Connection error', 'error');
    }
}

// ============================================================
// MODALS: Edit Course
// ============================================================
let availableCourseAdmins = [];

async function loadCourseAdmins() {
    try {
        const res = await fetch('/api/course-admins');
        const data = await res.json();
        if (data.status === 'success' && Array.isArray(data.data)) {
            availableCourseAdmins = data.data;
            populateCourseAdminDropdown();
        }
    } catch (e) {
        console.warn('Failed to load course admins:', e);
    }
}

function populateCourseAdminDropdown() {
    let html = '<option value="0">Select Course Admin...</option>';
    availableCourseAdmins.forEach(adm => {
        html += `<option value="${adm.id}">${esc(adm.name)} (${esc(adm.username)})</option>`;
    });
    ['add-course-admin', 'edit-course-admin'].forEach(selId => {
        const adminSelect = document.getElementById(selId);
        if (adminSelect) adminSelect.innerHTML = html;
    });
}

async function openEditCourseModal(preselect) {
    if (!currentUser || currentUser.role !== 'instituteadmin') {
        showToast('Only Institute Admin can edit course details', 'error');
        return;
    }
    let courseId = preselect;
    if (!courseId) {
        courseId = (courses && courses.length > 0) ? normId(courses[0].id) : '';
    }
    const c = courses.find(item => normId(item.id) === normId(courseId));
    if (!c) {
        showToast('Course not found', 'error');
        return;
    }

    // Set hidden ID
    document.getElementById('edit-course-id').value = c.id;

    // Set fields
    document.getElementById('edit-course-fullname').value = c.fullname || '';
    document.getElementById('edit-course-shortname').value = c.shortname || '';
    document.getElementById('edit-course-summary').value = c.summary || '';
    document.getElementById('edit-course-visible').value = (c.visible !== undefined && parseInt(c.visible) === 0) ? '0' : '1';

    // Populate and pre-select Course Category
    populateCategoryDropdowns();
    const catSelect = document.getElementById('edit-course-category');
    if (catSelect) {
        const catVal = c.category || c.category_id;
        if (catVal) catSelect.value = String(catVal);
    }

    // Populate and pre-select Course Admin
    await loadCourseAdmins();
    const adminSelect = document.getElementById('edit-course-admin');
    if (adminSelect) {
        adminSelect.value = c.course_admin_id ? String(c.course_admin_id) : '0';
    }

    const delBtn = document.getElementById('btn-edit-course-delete-icon');
    if (delBtn) {
        const isCourseAdmin = currentUser && currentUser.role === 'courseadmin';
        delBtn.style.display = isCourseAdmin ? 'none' : 'inline-flex';
    }

    document.getElementById('modal-edit-course').classList.add('visible');
}

function handleDeleteFromEditModal() {
    if (currentUser && currentUser.role === 'courseadmin') {
        return;
    }
    const courseId = normId(document.getElementById('edit-course-id').value);
    const c = courses.find(item => normId(item.id) === courseId);
    const courseName = c ? c.fullname : 'this course';
    closeModal('modal-edit-course');
    openDeleteCourseModal(courseId, courseName);
}

async function submitEditCourse() {
    const courseId = normId(document.getElementById('edit-course-id').value);
    const fullname = document.getElementById('edit-course-fullname').value.trim();
    const shortname = document.getElementById('edit-course-shortname').value.trim();
    const categoryEl = document.getElementById('edit-course-category');
    const category_id = categoryEl ? normId(categoryEl.value) : '';
    const summary = document.getElementById('edit-course-summary').value.trim();
    const visible = parseInt(document.getElementById('edit-course-visible').value);
    const adminSelect = document.getElementById('edit-course-admin');
    const course_admin_id = adminSelect ? normId(adminSelect.value) : 0;

    if (!fullname) {
        showToast('Course Full Name is required', 'error');
        return;
    }
    if (!shortname) {
        showToast('Course Code is required', 'error');
        return;
    }

    try {
        const res = await fetch('/api/course-update', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                course_id: courseId,
                fullname,
                shortname,
                category_id,
                summary,
                visible,
                course_admin_id
            })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast('Course updated successfully', 'success');
            closeModal('modal-edit-course');
            await loadCourses();
            if (currentUser && currentUser.role === 'instituteadmin' && typeof loadUsers === 'function') {
                loadUsers();
            }
        } else {
            showToast(data.message || 'Failed to update course', 'error');
        }
    } catch (e) {
        showToast('Network error while updating course', 'error');
    }
}

// ============================================================
// MODALS: Add Section
// ============================================================
function openAddSectionModal() {
    const select = document.getElementById('section-course-select');
    select.innerHTML = '';

    const editableCourses = courses.filter(c => c.can_edit);
    editableCourses.forEach(c => {
        const opt = document.createElement('option');
        opt.value = c.id;
        opt.textContent = c.shortname + ' - ' + c.fullname;
        if (activeCourseId && normId(c.id) === activeCourseId) opt.selected = true;
        select.appendChild(opt);
    });

    document.getElementById('section-name').value = '';
    document.getElementById('section-summary').value = '';
    document.getElementById('modal-add-section').classList.add('visible');
}

async function submitAddSection() {
    const courseId = normId(document.getElementById('section-course-select').value);
    const name = document.getElementById('section-name').value.trim();
    const summary = document.getElementById('section-summary').value.trim();

    if (!name) { showToast('Section name is required', 'error'); return; }

    try {
        const res = await fetch('/api/section-add', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ course_id: courseId, name, summary })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast(data.message, 'success');
            closeModal('modal-add-section');
            if (activeCourseId === courseId) openClassroom(courseId);
        } else {
            showToast(data.message || 'Failed to add section', 'error');
        }
    } catch (e) {
        showToast('Connection error', 'error');
    }
}

// ============================================================
// MODAL HELPERS & BODY SCROLL LOCK
// ============================================================
function updateBodyScrollState() {
    const isAnyModalOpen = !!(
        document.querySelector('.modal-overlay.visible') ||
        document.querySelector('.commander-modal-overlay[style*="display: flex"]') ||
        document.querySelector('.commander-modal-overlay[style*="display:flex"]') ||
        document.querySelector('.commandant-modal-overlay[style*="display: flex"]') ||
        document.querySelector('.commandant-modal-overlay[style*="display:flex"]')
    );
    if (isAnyModalOpen) {
        document.documentElement.style.overflowY = 'hidden';
        document.body.style.overflow = 'hidden';
    } else {
        document.documentElement.style.overflowY = '';
        document.body.style.overflow = '';
    }
}

function openModal(id) {
    const modal = document.getElementById(id);
    if (modal) {
        modal.classList.add('visible');
        updateBodyScrollState();
    }
}

function closeModal(id) {
    if (id === 'modal-user-form') {
        if (typeof closeDobCalendar === 'function') closeDobCalendar();
        if (typeof closeFieldInfoPopover === 'function') closeFieldInfoPopover();
    }
    const modal = document.getElementById(id);
    if (modal) modal.classList.remove('visible');
    updateBodyScrollState();
}

// Observe all modal overlays to automatically lock/unlock background scroll
const modalObserver = new MutationObserver(() => {
    updateBodyScrollState();
});

document.querySelectorAll('.modal-overlay, .commander-modal-overlay, .commandant-modal-overlay').forEach(overlay => {
    modalObserver.observe(overlay, { attributes: true, attributeFilter: ['class', 'style'] });
    overlay.addEventListener('click', (e) => {
        if (e.target === overlay) {
            overlay.classList.remove('visible');
            if (overlay.id === 'commander-lightbox-modal') {
                closeCommanderLightbox();
            }
            updateBodyScrollState();
        }
    });
});

// ============================================================
// TOAST
// ============================================================
let toastHideTimer = null;
function showToast(msg, type) {
    const toast = document.getElementById('toast');
    if (!toast) return;
    toast.textContent = msg;
    toast.className = 'toast ' + (type || 'info') + ' visible';
    if (toastHideTimer) clearTimeout(toastHideTimer);
    toastHideTimer = setTimeout(() => toast.classList.remove('visible'), 3500);
}

// ============================================================
// UTILS
// ============================================================
function esc(str) {
    if (!str) return '';
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
        .replace(/"/g,'&quot;').replace(/'/g,'&#039;');
}

function escJs(str) {
    if (!str) return '';
    return String(str)
        .replace(/\\/g, '\\\\')
        .replace(/'/g, "\\'")
        .replace(/"/g, '&quot;')
        .replace(/\n/g, ' ')
        .replace(/\r/g, '');
}

// ============================================================
// PREVIOUS COMMANDERS AUTO-SLIDER, LIGHTBOX & UPLOAD
// ============================================================
let cmdSliderPlaying = false; // Auto-scrolling disabled per user requirement
let cmdSliderUserPaused = true;
let cmdSliderRafId = null;
const cmdSliderSpeed = 0;
let cmdLightboxIndex = 0;
let allCommanders = [];
let cmdSliderInitialized = false;
let selectedCommanderFile = null;

function formatCmdFileSize(bytes) {
    if (!bytes || bytes === 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
}

function getBaselineCommanders() {
    const list = [];
    for (let i = 1; i <= 31; i++) {
        list.push({
            id: i,
            type: 'base',
            image_url: `previouscomd/${i}.jpg`,
            title: 'Previous Commander of Officers Training College',
            sub_title: 'Officers Training College, AMC Centre and College, Lucknow'
        });
    }
    return list;
}

let commandersLoaded = false;

async function fetchCommandersList() {
    try {
        const res = await fetch('/api/commanders');
        if (res.ok) {
            const data = await res.json();
            if (data && data.status === 'success' && Array.isArray(data.commanders)) {
                allCommanders = data.commanders;
                commandersLoaded = true;
                return;
            }
        }
    } catch (e) {
        console.warn('Could not fetch commanders list from API, using baseline:', e);
    }
    if (!commandersLoaded && (!allCommanders || allCommanders.length === 0)) {
        allCommanders = getBaselineCommanders();
    }
}

function renderCommandersTrack() {
    const track = document.getElementById('cmd-slider-track');
    if (!track) return;

    if (!allCommanders || allCommanders.length === 0) {
        track.innerHTML = `
            <div style="display:flex; flex-direction:column; align-items:center; justify-content:center; width:100%; min-height:160px; color:var(--text-muted); font-size:0.85rem; text-align:center; padding:1.5rem; gap:0.4rem;">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="opacity:0.4;"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><circle cx="8.5" cy="8.5" r="1.5"></circle><polyline points="21 15 16 10 5 21"></polyline></svg>
                <div style="font-weight:600;">No previous commander portraits currently displayed.</div>
                <div style="font-size:0.75rem; opacity:0.75;">Click the <strong>[ 🖼️ ▾ ]</strong> button above to add a portrait.</div>
            </div>
        `;
        return;
    }

    // Render two full sets for seamless infinite loop
    let cardsHtml = '';
    for (let set = 0; set < 2; set++) {
        allCommanders.forEach((cmd, idx) => {
            const safeTitle = esc(cmd.title || 'Previous Commander of Officers Training College');
            cardsHtml += `
                <div class="commander-card" data-idx="${idx}" onclick="openCommanderLightbox(${idx})" title="View Portrait">
                    <div class="commander-img-frame">
                        <img src="${esc(cmd.image_url)}" alt="${safeTitle}" loading="lazy" class="commander-portrait" onerror="this.onerror=null;this.style.opacity='0.2';">
                    </div>
                </div>
            `;
        });
    }
    track.innerHTML = cardsHtml;
}

async function initCommandersSlider() {
    if (cmdSliderInitialized) return;
    const track = document.getElementById('cmd-slider-track');
    const viewport = document.getElementById('cmd-slider-viewport');
    if (!track || !viewport) return;

    cmdSliderInitialized = true;
    cmdSliderPlaying = false;
    cmdSliderUserPaused = true;

    await fetchCommandersList();
    renderCommandersTrack();
    initCurrentCommandersSlider();

    // Normalizing wrap on user scroll (drag or touch)
    viewport.addEventListener('scroll', () => {
        const halfWidth = track.scrollWidth / 2;
        if (halfWidth > 0) {
            if (viewport.scrollLeft >= halfWidth * 1.5) {
                viewport.scrollLeft -= halfWidth;
            } else if (viewport.scrollLeft < 0) {
                viewport.scrollLeft += halfWidth;
            }
        }
    }, { passive: true });

    // Mouse drag support
    let isMouseDown = false;
    let startX = 0;
    let scrollLeftStart = 0;

    viewport.addEventListener('mousedown', (e) => {
        isMouseDown = true;
        startX = e.pageX - viewport.offsetLeft;
        scrollLeftStart = viewport.scrollLeft;
    });

    window.addEventListener('mouseup', () => {
        isMouseDown = false;
    });

    viewport.addEventListener('mousemove', (e) => {
        if (!isMouseDown) return;
        e.preventDefault();
        const x = e.pageX - viewport.offsetLeft;
        const walk = (x - startX) * 1.4;
        viewport.scrollLeft = scrollLeftStart - walk;
    });

    // Touch swipe support
    let touchStartX = 0;
    let touchScrollStart = 0;
    viewport.addEventListener('touchstart', (e) => {
        touchStartX = e.touches[0].pageX;
        touchScrollStart = viewport.scrollLeft;
    }, { passive: true });

    viewport.addEventListener('touchmove', (e) => {
        const x = e.touches[0].pageX;
        const walk = (x - touchStartX) * 1.4;
        viewport.scrollLeft = touchScrollStart - walk;
    }, { passive: true });

    initCommanderUploadDropzone();
}

function startCommanderSliderLoop() {
    // Auto-scroll disabled per user request
    if (cmdSliderRafId) {
        cancelAnimationFrame(cmdSliderRafId);
        cmdSliderRafId = null;
    }
}

function toggleCommanderSliderPlay() {
    // Kept for backward compatibility if ever called
    cmdSliderUserPaused = !cmdSliderUserPaused;
    cmdSliderPlaying = !cmdSliderUserPaused;
}

function stepCommanderSlider(direction) {
    const viewport = document.getElementById('cmd-slider-viewport');
    const track = document.getElementById('cmd-slider-track');
    if (!viewport || !track) return;

    const card = track.querySelector('.commander-card');
    const cardWidth = card ? (card.offsetWidth + 18) : 200;
    const stepSize = cardWidth * 2; // step by 2 cards (~400px)
    const halfWidth = track.scrollWidth / 2;

    if (direction < 0 && viewport.scrollLeft <= stepSize) {
        // Wrap to second identical set before scrolling left
        viewport.scrollLeft += halfWidth;
    } else if (direction > 0 && viewport.scrollLeft >= halfWidth - stepSize) {
        // Wrap to first identical set before scrolling right
        viewport.scrollLeft -= halfWidth;
    }

    viewport.scrollBy({ left: direction * stepSize, behavior: 'smooth' });
}

let activeCommanderLightboxMode = 'previous'; // 'previous' or 'current'

// Lightbox modal methods
function openCommanderLightbox(index) {
    if (!allCommanders || allCommanders.length === 0) return;
    activeCommanderLightboxMode = 'previous';
    cmdLightboxIndex = parseInt(index) || 0;
    if (cmdLightboxIndex < 0) cmdLightboxIndex = 0;
    if (cmdLightboxIndex >= allCommanders.length) cmdLightboxIndex = allCommanders.length - 1;

    updateCommanderLightboxView();
    const modal = document.getElementById('commander-lightbox-modal');
    if (modal) {
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
    }
}

function openCurrentCommanderLightbox(index) {
    if (!allCurrentCommanders || allCurrentCommanders.length === 0) return;
    activeCommanderLightboxMode = 'current';
    cmdLightboxIndex = parseInt(index) || 0;
    if (cmdLightboxIndex < 0) cmdLightboxIndex = 0;
    if (cmdLightboxIndex >= allCurrentCommanders.length) cmdLightboxIndex = allCurrentCommanders.length - 1;

    updateCommanderLightboxView();
    const modal = document.getElementById('commander-lightbox-modal');
    if (modal) {
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
    }
}

function closeCommanderLightbox() {
    const modal = document.getElementById('commander-lightbox-modal');
    if (modal) {
        modal.style.display = 'none';
    }
    updateBodyScrollState();
}

function handleCommanderLightboxOverlayClick(e) {
    if (e.target.id === 'commander-lightbox-modal') {
        closeCommanderLightbox();
    }
}

let lastCmdLightboxNavTime = 0;
function navigateCommanderLightbox(dir) {
    const list = activeCommanderLightboxMode === 'current' ? allCurrentCommanders : allCommanders;
    if (!list || list.length === 0) return;
    const now = Date.now();
    if (now - lastCmdLightboxNavTime < 150) return;
    lastCmdLightboxNavTime = now;

    cmdLightboxIndex += dir;
    if (cmdLightboxIndex >= list.length) cmdLightboxIndex = 0;
    if (cmdLightboxIndex < 0) cmdLightboxIndex = list.length - 1;
    updateCommanderLightboxView();
}

function updateCommanderLightboxView() {
    const img = document.getElementById('commander-modal-img');
    const caption = document.getElementById('commander-modal-caption');
    const heading = document.querySelector('.commander-modal-heading');
    const list = activeCommanderLightboxMode === 'current' ? allCurrentCommanders : allCommanders;
    const cmd = list[cmdLightboxIndex];
    if (!cmd) return;

    if (heading) {
        heading.textContent = activeCommanderLightboxMode === 'current'
            ? 'Officers Training College — Current Leadership'
            : 'Officers Training College — Roll of Honour';
    }
    if (img) {
        img.src = cmd.image_url;
        img.alt = cmd.title || (activeCommanderLightboxMode === 'current' ? 'Current Commander of Officers Training College' : 'Previous Commander of Officers Training College');
    }
    if (caption) {
        caption.textContent = cmd.sub_title || 'Officers Training College, AMC Centre and College, Lucknow';
    }
}

// ============================================================
// ADD COMMANDER MODAL & UPLOAD HANDLING (Institute Admin Only)
// ============================================================
function openAddCommanderModal() {
    if (!currentUser || currentUser.role !== 'instituteadmin') {
        showToast('Access restricted: Only Institute Administrators can add commander portraits.', 'error');
        return;
    }
    selectedCommanderFile = null;
    const fileInput = document.getElementById('cmd-file-input');
    if (fileInput) fileInput.value = '';

    const promptEl = document.getElementById('cmd-dropzone-prompt');
    if (promptEl) promptEl.style.display = 'block';

    const prevContainer = document.getElementById('cmd-preview-container');
    if (prevContainer) prevContainer.style.display = 'none';

    const errEl = document.getElementById('cmd-upload-error');
    if (errEl) {
        errEl.textContent = '';
        errEl.style.display = 'none';
    }

    const progContainer = document.getElementById('cmd-upload-progress');
    if (progContainer) progContainer.style.display = 'none';

    const modal = document.getElementById('modal-add-commander');
    if (modal) {
        modal.classList.add('visible');
        document.body.style.overflow = 'hidden';
    }
}

function closeAddCommanderModal() {
    const modal = document.getElementById('modal-add-commander');
    if (modal) {
        modal.classList.remove('visible');
    }
    updateBodyScrollState();
    selectedCommanderFile = null;
}

function handleCommanderModalOverlayClick(e) {
    if (e.target.id === 'modal-add-commander') {
        closeAddCommanderModal();
    }
}

function initCommanderUploadDropzone() {
    const dropzone = document.getElementById('cmd-upload-dropzone');
    if (!dropzone) return;

    ['dragenter', 'dragover'].forEach(eventName => {
        dropzone.addEventListener(eventName, (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropzone.classList.add('dragover');
        }, false);
    });

    ['dragleave', 'drop'].forEach(eventName => {
        dropzone.addEventListener(eventName, (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropzone.classList.remove('dragover');
        }, false);
    });

    dropzone.addEventListener('drop', (e) => {
        const dt = e.dataTransfer;
        if (dt && dt.files && dt.files.length > 0) {
            handleCommanderFileSelected(dt.files[0]);
        }
    }, false);
}

function handleCommanderFileSelect(event) {
    if (event.target && event.target.files && event.target.files.length > 0) {
        handleCommanderFileSelected(event.target.files[0]);
    }
}

function handleCommanderFileSelected(file) {
    if (!file) return;

    const validTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
    if (!validTypes.includes(file.type.toLowerCase()) && !/\.(jpe?g|png|webp)$/i.test(file.name)) {
        const errEl = document.getElementById('cmd-upload-error');
        if (errEl) {
            errEl.textContent = 'Invalid file format. Please select a JPG, PNG, or WEBP image.';
            errEl.style.display = 'block';
        }
        return;
    }

    if (file.size > 15 * 1024 * 1024) {
        const errEl = document.getElementById('cmd-upload-error');
        if (errEl) {
            errEl.textContent = 'Image exceeds 15MB limit. Please select a smaller photo.';
            errEl.style.display = 'block';
        }
        return;
    }

    selectedCommanderFile = file;

    const errEl = document.getElementById('cmd-upload-error');
    if (errEl) errEl.style.display = 'none';

    const reader = new FileReader();
    reader.onload = function(e) {
        const prevImg = document.getElementById('cmd-preview-img');
        const prevName = document.getElementById('cmd-preview-name');
        const prevSize = document.getElementById('cmd-preview-size');
        const prevContainer = document.getElementById('cmd-preview-container');
        const promptEl = document.getElementById('cmd-dropzone-prompt');

        if (prevImg) prevImg.src = e.target.result;
        if (prevName) prevName.textContent = file.name;
        if (prevSize) prevSize.textContent = formatCmdFileSize(file.size);
        if (prevContainer) prevContainer.style.display = 'flex';
        if (promptEl) promptEl.style.display = 'none';
    };
    reader.readAsDataURL(file);
}

function submitAddCommander(event) {
    if (event) event.preventDefault();

    if (!currentUser || currentUser.role !== 'instituteadmin') {
        showToast('Access denied: Only Institute Administrators can upload commander portraits.', 'error');
        closeAddCommanderModal();
        return;
    }

    const errEl = document.getElementById('cmd-upload-error');
    if (!selectedCommanderFile) {
        if (errEl) {
            errEl.textContent = 'Please choose a commander portrait image to upload.';
            errEl.style.display = 'block';
        }
        return;
    }

    const titleVal = '';
    const subVal = '';

    const submitBtn = document.getElementById('cmd-modal-submit-btn');
    const submitText = document.getElementById('cmd-modal-submit-text');
    const cancelBtn = document.getElementById('cmd-modal-cancel-btn');
    const progContainer = document.getElementById('cmd-upload-progress');
    const progBar = document.getElementById('cmd-upload-bar');
    const progPercent = document.getElementById('cmd-upload-percent');

    if (submitBtn) submitBtn.disabled = true;
    if (cancelBtn) cancelBtn.disabled = true;
    if (submitText) submitText.textContent = 'Uploading...';
    if (progContainer) progContainer.style.display = 'block';
    if (progBar) progBar.style.width = '0%';
    if (progPercent) progPercent.textContent = '0%';
    if (errEl) errEl.style.display = 'none';

    const formData = new FormData();
    formData.append('image', selectedCommanderFile);
    if (titleVal) formData.append('title', titleVal);
    if (subVal) formData.append('sub_title', subVal);

    const xhr = new XMLHttpRequest();
    xhr.open('POST', '/api/commanders/upload', true);
    const cmdUploadToken = csrfToken || sessionStorage.getItem('ek_csrf_token') || '';
    if (cmdUploadToken) {
        xhr.setRequestHeader('X-CSRF-Token', cmdUploadToken);
    }

    xhr.upload.onprogress = (e) => {
        if (e.lengthComputable) {
            const percent = Math.round((e.loaded / e.total) * 100);
            if (progBar) progBar.style.width = percent + '%';
            if (progPercent) progPercent.textContent = percent + '%';
        }
    };

    xhr.onload = () => {
        let resp = null;
        try {
            resp = JSON.parse(xhr.responseText);
        } catch (ex) {
            resp = null;
        }

        if (xhr.status >= 200 && xhr.status < 300 && resp && resp.status === 'success') {
            if (progBar) progBar.style.width = '100%';
            if (progPercent) progPercent.textContent = '100%';

            if (resp.commander) {
                allCommanders.push(resp.commander);
            } else {
                allCommanders.push({
                    id: allCommanders.length + 1,
                    image_url: 'previouscomd/1.jpg',
                    title: titleVal || 'Previous Commander of Officers Training College',
                    sub_title: subVal || 'Officers Training College, AMC Centre and College, Lucknow'
                });
            }

            // Re-render slider track with new commander included
            renderCommandersTrack();

            showToast(resp.message || 'Commander portrait added successfully', 'success');
            closeAddCommanderModal();
        } else {
            const msg = (resp && resp.message) ? resp.message : ('Upload failed (HTTP ' + xhr.status + ')');
            if (errEl) {
                errEl.textContent = msg;
                errEl.style.display = 'block';
            }
            showToast(msg, 'error');
        }

        if (submitBtn) submitBtn.disabled = false;
        if (cancelBtn) cancelBtn.disabled = false;
        if (submitText) submitText.textContent = 'Add Commander';
    };

    xhr.onerror = () => {
        const msg = 'Network connection error while uploading commander image.';
        if (errEl) {
            errEl.textContent = msg;
            errEl.style.display = 'block';
        }
        showToast(msg, 'error');
        if (submitBtn) submitBtn.disabled = false;
        if (cancelBtn) cancelBtn.disabled = false;
        if (submitText) submitText.textContent = 'Add Commander';
    };

    xhr.send(formData);
}

// ============================================================
// COMMANDER IMAGE MANAGEMENT DROPDOWN (Add & Delete Controls)
// ============================================================
function toggleCommanderManageMenu(e) {
    if (e) {
        e.preventDefault();
        e.stopPropagation();
    }
    const menu = document.getElementById('cmd-manage-menu');
    if (!menu) return;
    const isShowing = menu.style.display === 'flex' || menu.style.display === 'block';
    menu.style.display = isShowing ? 'none' : 'flex';
}

function closeCommanderManageMenu() {
    const menu = document.getElementById('cmd-manage-menu');
    if (menu) menu.style.display = 'none';
}

// Close commander management dropdown when clicking anywhere outside
document.addEventListener('click', (e) => {
    const wrapper = document.getElementById('cmd-manage-wrapper');
    if (wrapper && !wrapper.contains(e.target)) {
        closeCommanderManageMenu();
    }
    const currWrapper = document.getElementById('curr-cmd-manage-wrapper');
    if (currWrapper && !currWrapper.contains(e.target)) {
        closeCurrentCommanderManageMenu();
    }
});

// ============================================================
// DELETE COMMANDER MODAL & ACTIONS (Institute Admin Only)
// ============================================================
function openDeleteCommanderModal() {
    if (!currentUser || currentUser.role !== 'instituteadmin') {
        showToast('Access restricted: Only Institute Administrators can delete commander portraits.', 'error');
        return;
    }
    const modal = document.getElementById('modal-delete-commander');
    if (modal) {
        renderDeleteCommanderGrid();
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
    }
}

function closeDeleteCommanderModal() {
    const modal = document.getElementById('modal-delete-commander');
    if (modal) modal.style.display = 'none';
    updateBodyScrollState();
}

function handleCommanderDeleteModalOverlayClick(e) {
    if (e.target.id === 'modal-delete-commander') {
        closeDeleteCommanderModal();
    }
}

function renderDeleteCommanderGrid() {
    const grid = document.getElementById('cmd-delete-grid');
    if (!grid) return;
    if (!allCommanders || allCommanders.length === 0) {
        grid.innerHTML = '<div style="grid-column: 1/-1; text-align: center; padding: 2rem; color: var(--text-muted);">No commander portraits found.</div>';
        return;
    }
    let html = '';
    allCommanders.forEach((cmd, idx) => {
        const title = esc(cmd.title || `Commander #${cmd.id}`);
        const isCustom = cmd.type === 'custom';
        const typeBadge = isCustom ? '<span style="font-size:0.65rem; background:rgba(212,175,55,0.2); color:#f3d779; padding:2px 6px; border-radius:4px; font-weight:700;">Uploaded</span>' : '';
        html += `
            <div style="background: rgba(255,255,255,0.03); border: 1px solid var(--border-color, rgba(255,255,255,0.1)); border-radius: 8px; padding: 0.5rem; display: flex; flex-direction: column; align-items: center; text-align: center; gap: 0.4rem;">
                <div style="width: 100%; aspect-ratio: 3/4; overflow: hidden; border-radius: 6px; background: #000;">
                    <img src="${esc(cmd.image_url)}" alt="${title}" style="width: 100%; height: 100%; object-fit: cover;" onerror="this.onerror=null;this.style.opacity='0.2';">
                </div>
                ${typeBadge}
                <div style="font-size: 0.72rem; font-weight: 700; color: var(--text-main); line-height: 1.2; max-height: 2.4em; overflow: hidden; text-overflow: ellipsis; width: 100%;">
                    ${title}
                </div>
                <button type="button" class="btn-slider-ctrl btn-slider-delete" style="width: 100%; justify-content: center; padding: 0.3rem 0.4rem; font-size: 0.72rem;" onclick="executeDeleteCommander(${idx})">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                    <span>Delete</span>
                </button>
            </div>
        `;
    });
    grid.innerHTML = html;
}

async function executeDeleteCommander(index) {
    if (!currentUser || currentUser.role !== 'instituteadmin') {
        showToast('Access denied: Only Institute Administrators can delete commander portraits.', 'error');
        return;
    }
    const cmd = allCommanders[index];
    if (!cmd) return;
    const name = cmd.title || `Commander #${cmd.id}`;
    if (!confirm(`Are you sure you want to delete "${name}" from the Roll of Honour?`)) {
        return;
    }
    try {
        const payload = {
            id: cmd.id,
            db_id: cmd.db_id || 0,
            base_id: cmd.base_id || (cmd.type === 'base' ? cmd.id : 0),
            type: cmd.type || 'base'
        };
        const token = csrfToken || sessionStorage.getItem('ek_csrf_token') || '';
        const res = await fetch('/api/commanders/delete', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': token
            },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (res.ok && data.status === 'success') {
            showToast(data.message || 'Commander portrait deleted successfully', 'success');
            await fetchCommandersList();
            renderCommandersTrack();
            renderDeleteCommanderGrid();
            const lbModal = document.getElementById('commander-lightbox-modal');
            if (lbModal && lbModal.style.display !== 'none') {
                closeCommanderLightbox();
            }
        } else {
            showToast(data.message || 'Failed to delete portrait', 'error');
        }
    } catch (err) {
        console.error('Error deleting commander portrait:', err);
        showToast('Network error while deleting commander portrait', 'error');
    }
}

async function deleteCurrentLightboxCommander() {
    await executeDeleteCommander(cmdLightboxIndex);
}

// ============================================================
// CURRENT COMMANDERS AUTO-SLIDER, MANAGEMENT & UPLOAD
// ============================================================
let allCurrentCommanders = [];
let currCmdSliderInitialized = false;
let selectedCurrentCommanderFile = null;

function getBaselineCurrentCommanders() {
    return [{
        id: 1,
        base_id: 1,
        type: 'base',
        image_url: 'currentcomd/1.jpg',
        title: 'Current Commander of Officers Training College',
        sub_title: 'Officers Training College, AMC Centre and College, Lucknow'
    }];
}

let currentCommandersLoaded = false;

async function fetchCurrentCommandersList() {
    try {
        const res = await fetch('/api/current-commanders');
        if (res.ok) {
            const data = await res.json();
            if (data && data.status === 'success' && Array.isArray(data.commanders)) {
                allCurrentCommanders = data.commanders;
                currentCommandersLoaded = true;
                return;
            }
        }
    } catch (e) {
        console.warn('Could not fetch current commanders list from API, using baseline:', e);
    }
    if (!currentCommandersLoaded && (!allCurrentCommanders || allCurrentCommanders.length === 0)) {
        allCurrentCommanders = getBaselineCurrentCommanders();
    }
}

function renderCurrentCommandersTrack() {
    const track = document.getElementById('curr-cmd-slider-track');
    if (!track) return;

    if (!allCurrentCommanders || allCurrentCommanders.length === 0) {
        track.innerHTML = `
            <div style="display:flex; flex-direction:column; align-items:center; justify-content:center; width:100%; min-height:180px; color:var(--text-muted); font-size:0.88rem; text-align:center; padding:2rem; gap:0.5rem;">
                <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="opacity:0.4;"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><circle cx="8.5" cy="8.5" r="1.5"></circle><polyline points="21 15 16 10 5 21"></polyline></svg>
                <div style="font-weight:700;">No current commander portraits uploaded yet.</div>
                <div style="font-size:0.75rem; opacity:0.75;">Click the <strong>[ 🖼️ ▾ ]</strong> button above to upload the active Commandant portrait.</div>
            </div>
        `;
        return;
    }

    let cardsHtml = '';
    allCurrentCommanders.forEach((cmd, idx) => {
        const safeTitle = esc(cmd.title || 'Lt Gen Shivinder Singh, AVSM');
        const safeSub = esc(cmd.sub_title || 'Comdt AMC C & C & OIC Records');
        cardsHtml += `
            <div class="curr-cmd-executive-card" data-idx="${idx}" onclick="openCurrentCommanderDetails(${idx})" title="Click to view details & bio-data">
                <div class="curr-cmd-photo-frame">
                    <img src="${esc(cmd.image_url)}" alt="${safeTitle}" loading="lazy" class="curr-cmd-photo" onerror="this.onerror=null;this.style.opacity='0.2';">
                    <div class="curr-cmd-hover-action">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line><line x1="11" y1="8" x2="11" y2="14"></line><line x1="8" y1="11" x2="14" y2="11"></line></svg>
                        <span>View Details & Bio</span>
                    </div>
                </div>
            </div>
        `;
    });
    track.innerHTML = cardsHtml;
}

let activeCurrentCommanderDetailIndex = 0;

function openCurrentCommanderDetails(index) {
    if (!allCurrentCommanders || allCurrentCommanders.length === 0) return;
    const idx = parseInt(index) || 0;
    activeCurrentCommanderDetailIndex = idx;
    const cmd = allCurrentCommanders[idx];
    if (!cmd) return;

    const modal = document.getElementById('modal-current-commander-details');
    if (!modal) return;

    const photoEl = document.getElementById('curr-cmd-detail-photo');
    const nameEl = document.getElementById('curr-cmd-detail-name');
    const roleEl = document.getElementById('curr-cmd-detail-role');
    const bannerEl = document.getElementById('curr-cmd-detail-banner');
    const bioTitleEl = document.getElementById('curr-cmd-detail-bio-title');
    const bioSubEl = document.getElementById('curr-cmd-detail-bio-sub');
    const bodyEl = document.getElementById('curr-cmd-detail-body');
    const editBtn = document.getElementById('btn-edit-current-commander-bio');

    const name = cmd.title || 'Lt Gen Shivinder Singh, AVSM';
    const role = cmd.sub_title || 'Comdt AMC C & C & OIC Records';
    const banner = cmd.banner_title || "AMC CENTRE & COLLEGE COMMANDANT'S PAGE";
    const bioData = cmd.bio_data || `1.   Lt Gen Shivinder Singh is an alumnus of the prestigious Armed Forces Medical College, Pune and was commissioned in the Army Medical Corps on 25 Dec 1987.\n\n2.   After completion of internship from Army Hosp R&R, during the initial phase of his service, the Gen Offr served with the Indian Peace Keeping Force (IPKF) in Sri Lanka as MO of 336 Fd Hosp, 36 Div deployed there and then 357 Fd Hosp, 57 Inf Div (IPKF & 3 Corps). The Gen Offr thereafter completed post graduation in Anaesthesiology from AFMC Pune in 1995. The Gen offr did Post Doctoral Certificate Course (Cardiac Critical Care) from the Escorts Heart Institute & Research Centre in 2003, Diploma in Critical Care Medicine from Indian Society of Critical Care Medicine in 2004 and Expeditionary Medical Support Course with US AF, from San Antonio, Texas in 2007. He also did Post Graduate Diploma in Healthcare Management from Baba Bhim Rao Ambedkar University in 2010.\n\n3.   In his 37 yrs of distinguished career, the Gen offr served as a Spl (Anaesthesiology) in multiple AFMS establishments first as a Graded Specialist at 181 MH (HQ, 5 Mtn Div), MH Jaipur, MH Ahmedabad and with UN mission at Sierra Leone and then as a Classified Specialist at Base Hospital Delhi Cantt, AFMC Pune and CH(EC). He was also appointed as Senior Advisor (Anaesthesiology) at CH(WC) Chandimandir, Professor & HOD at AFMC Pune and Consultant (Anaesthesiology) at Army Hosp (R&R) Delhi Cantt. Later he was appointed as Dy Comdt & CI at AMC Centre & College, Lucknow.`;

    if (photoEl) photoEl.src = cmd.image_url;
    if (nameEl) nameEl.textContent = name;
    if (roleEl) roleEl.textContent = role;
    if (bannerEl) bannerEl.innerHTML = `<span>${esc(banner)}</span>`;
    if (bioTitleEl) bioTitleEl.textContent = `BIO-DATA : ${name.toUpperCase()}`;
    if (bioSubEl) bioSubEl.textContent = role.toUpperCase();

    // Render numbered bio paragraphs matching the uploaded design
    if (bodyEl) {
        const paragraphs = bioData.split(/\n\s*\n/).filter(p => p.trim().length > 0);
        let bioHtml = '';
        paragraphs.forEach((p, pIdx) => {
            const trimmed = p.trim();
            const numMatch = trimmed.match(/^(\d+)[\.\)]\s*([\s\S]*)$/);
            let numStr = String(pIdx + 1).padStart(2, '0');
            let contentStr = trimmed;
            if (numMatch) {
                numStr = String(numMatch[1]).padStart(2, '0');
                contentStr = numMatch[2].trim();
            }
            bioHtml += `
                <div class="commandant-bio-paragraph">
                    <div class="commandant-bio-num">${esc(numStr)}</div>
                    <div class="commandant-bio-text">${esc(contentStr)}</div>
                </div>
            `;
        });
        bodyEl.innerHTML = bioHtml;
    }

    if (editBtn) {
        editBtn.style.display = (currentUser && currentUser.role === 'instituteadmin') ? 'inline-flex' : 'none';
    }

    modal.style.display = 'flex';
    updateBodyScrollState();
}

function closeCurrentCommanderDetails() {
    const modal = document.getElementById('modal-current-commander-details');
    if (modal) {
        modal.style.display = 'none';
        updateBodyScrollState();
    }
}

function handleCurrentCommanderDetailsOverlayClick(e) {
    if (e.target.id === 'modal-current-commander-details') {
        closeCurrentCommanderDetails();
    }
}

function openEditCurrentCommanderBioModal() {
    const cmd = allCurrentCommanders[activeCurrentCommanderDetailIndex];
    if (!cmd) return;

    const idInput = document.getElementById('edit-curr-cmd-id');
    const dbIdInput = document.getElementById('edit-curr-cmd-db-id');
    const typeInput = document.getElementById('edit-curr-cmd-type');
    const nameInput = document.getElementById('edit-curr-cmd-name');
    const roleInput = document.getElementById('edit-curr-cmd-role');
    const bannerInput = document.getElementById('edit-curr-cmd-banner');
    const bioInput = document.getElementById('edit-curr-cmd-biodata');

    if (idInput) idInput.value = cmd.id || 0;
    if (dbIdInput) dbIdInput.value = cmd.db_id || 0;
    if (typeInput) typeInput.value = cmd.type || '';
    if (nameInput) nameInput.value = cmd.title || 'Lt Gen Shivinder Singh, AVSM';
    if (roleInput) roleInput.value = cmd.sub_title || 'Comdt AMC C & C & OIC Records';
    if (bannerInput) bannerInput.value = cmd.banner_title || "AMC CENTRE & COLLEGE COMMANDANT'S PAGE";
    if (bioInput) bioInput.value = cmd.bio_data || `1.   Lt Gen Shivinder Singh is an alumnus of the prestigious Armed Forces Medical College, Pune and was commissioned in the Army Medical Corps on 25 Dec 1987.\n\n2.   After completion of internship from Army Hosp R&R, during the initial phase of his service, the Gen Offr served with the Indian Peace Keeping Force (IPKF) in Sri Lanka as MO of 336 Fd Hosp, 36 Div deployed there and then 357 Fd Hosp, 57 Inf Div (IPKF & 3 Corps). The Gen Offr thereafter completed post graduation in Anaesthesiology from AFMC Pune in 1995. The Gen offr did Post Doctoral Certificate Course (Cardiac Critical Care) from the Escorts Heart Institute & Research Centre in 2003, Diploma in Critical Care Medicine from Indian Society of Critical Care Medicine in 2004 and Expeditionary Medical Support Course with US AF, from San Antonio, Texas in 2007. He also did Post Graduate Diploma in Healthcare Management from Baba Bhim Rao Ambedkar University in 2010.\n\n3.   In his 37 yrs of distinguished career, the Gen offr served as a Spl (Anaesthesiology) in multiple AFMS establishments first as a Graded Specialist at 181 MH (HQ, 5 Mtn Div), MH Jaipur, MH Ahmedabad and with UN mission at Sierra Leone and then as a Classified Specialist at Base Hospital Delhi Cantt, AFMC Pune and CH(EC). He was also appointed as Senior Advisor (Anaesthesiology) at CH(WC) Chandimandir, Professor & HOD at AFMC Pune and Consultant (Anaesthesiology) at Army Hosp (R&R) Delhi Cantt. Later he was appointed as Dy Comdt & CI at AMC Centre & College, Lucknow.`;

    // Hide details modal so edit box opens directly front-and-center
    const detailsModal = document.getElementById('modal-current-commander-details');
    if (detailsModal) {
        detailsModal.style.display = 'none';
    }

    const editModal = document.getElementById('modal-edit-current-commander-bio');
    if (editModal) {
        editModal.style.display = 'flex';
        editModal.classList.add('visible');
    }
    updateBodyScrollState();
}

function closeEditCurrentCommanderBioModal() {
    const editModal = document.getElementById('modal-edit-current-commander-bio');
    if (editModal) {
        editModal.style.display = 'none';
        editModal.classList.remove('visible');
    }
    updateBodyScrollState();
    // Return to the details modal view
    openCurrentCommanderDetails(activeCurrentCommanderDetailIndex);
}

function handleEditCurrentCommanderBioOverlayClick(e) {
    if (e.target.id === 'modal-edit-current-commander-bio') {
        closeEditCurrentCommanderBioModal();
    }
}

async function submitEditCurrentCommanderBio(e) {
    if (e) e.preventDefault();
    if (!currentUser || currentUser.role !== 'instituteadmin') {
        showToast('Access denied: Only Institute Administrators can edit commander details.', 'error');
        return;
    }

    const saveBtn = document.getElementById('btn-save-curr-cmd-bio');
    if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.textContent = 'Saving...';
    }

    try {
        const payload = {
            id: normId(document.getElementById('edit-curr-cmd-id').value),
            db_id: normId(document.getElementById('edit-curr-cmd-db-id').value),
            type: document.getElementById('edit-curr-cmd-type').value || '',
            title: document.getElementById('edit-curr-cmd-name').value.trim(),
            sub_title: document.getElementById('edit-curr-cmd-role').value.trim(),
            banner_title: document.getElementById('edit-curr-cmd-banner').value.trim(),
            bio_data: document.getElementById('edit-curr-cmd-biodata').value.trim()
        };

        const token = csrfToken || sessionStorage.getItem('ek_csrf_token') || '';
        const res = await fetch('/api/current-commanders/update', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': token
            },
            body: JSON.stringify(payload)
        });

        const data = await res.json();
        if (res.ok && data.status === 'success') {
            showToast(data.message || 'Details updated successfully', 'success');
            const editModal = document.getElementById('modal-edit-current-commander-bio');
            if (editModal) {
                editModal.style.display = 'none';
                editModal.classList.remove('visible');
            }
            await fetchCurrentCommandersList();
            renderCurrentCommandersTrack();
            openCurrentCommanderDetails(activeCurrentCommanderDetailIndex);
        } else {
            showToast(data.message || 'Failed to update details', 'error');
        }
    } catch (err) {
        console.error('Error updating commander details:', err);
        showToast('Network error while saving details', 'error');
    } finally {
        if (saveBtn) {
            saveBtn.disabled = false;
            saveBtn.textContent = 'Save Changes';
        }
    }
}

async function initCurrentCommandersSlider() {
    if (currCmdSliderInitialized) return;
    const track = document.getElementById('curr-cmd-slider-track');
    if (!track) return;

    currCmdSliderInitialized = true;
    await fetchCurrentCommandersList();
    renderCurrentCommandersTrack();
    initCurrentCommanderUploadDropzone();
}

function stepCurrentCommanderSlider(direction) {
    // Retained for backward compatibility
}

function toggleCurrentCommanderManageMenu(e) {
    if (e) {
        e.preventDefault();
        e.stopPropagation();
    }
    const menu = document.getElementById('curr-cmd-manage-menu');
    if (!menu) return;
    const isShowing = menu.style.display === 'flex' || menu.style.display === 'block';
    menu.style.display = isShowing ? 'none' : 'flex';
}

function closeCurrentCommanderManageMenu() {
    const menu = document.getElementById('curr-cmd-manage-menu');
    if (menu) menu.style.display = 'none';
}

function openAddCurrentCommanderModal() {
    if (!currentUser || currentUser.role !== 'instituteadmin') {
        showToast('Access restricted: Only Institute Administrators can add commander portraits.', 'error');
        return;
    }
    selectedCurrentCommanderFile = null;
    const fileInput = document.getElementById('curr-cmd-file-input');
    if (fileInput) fileInput.value = '';

    const promptEl = document.getElementById('curr-cmd-dropzone-prompt');
    if (promptEl) promptEl.style.display = 'block';

    const prevContainer = document.getElementById('curr-cmd-preview-container');
    if (prevContainer) prevContainer.style.display = 'none';

    const errEl = document.getElementById('curr-cmd-upload-error');
    if (errEl) {
        errEl.textContent = '';
        errEl.style.display = 'none';
    }

    const progContainer = document.getElementById('curr-cmd-upload-progress');
    if (progContainer) progContainer.style.display = 'none';

    const submitBtn = document.getElementById('curr-cmd-modal-submit-btn');
    if (submitBtn) submitBtn.disabled = false;

    const modal = document.getElementById('modal-add-current-commander');
    if (modal) {
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
    }
}

function closeAddCurrentCommanderModal() {
    const modal = document.getElementById('modal-add-current-commander');
    if (modal) modal.style.display = 'none';
    updateBodyScrollState();
}

function handleCurrentCommanderModalOverlayClick(e) {
    if (e.target.id === 'modal-add-current-commander') {
        closeAddCurrentCommanderModal();
    }
}

function initCurrentCommanderUploadDropzone() {
    const dropzone = document.getElementById('curr-cmd-upload-dropzone');
    if (!dropzone) return;

    ['dragenter', 'dragover'].forEach(name => {
        dropzone.addEventListener(name, (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropzone.classList.add('drag-active');
        }, false);
    });

    ['dragleave', 'drop'].forEach(name => {
        dropzone.addEventListener(name, (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropzone.classList.remove('drag-active');
        }, false);
    });

    dropzone.addEventListener('drop', (e) => {
        const dt = e.dataTransfer;
        if (dt && dt.files && dt.files.length > 0) {
            validateAndSelectCurrentCommanderFile(dt.files[0]);
        }
    }, false);
}

function handleCurrentCommanderFileSelect(e) {
    if (e.target.files && e.target.files.length > 0) {
        validateAndSelectCurrentCommanderFile(e.target.files[0]);
    }
}

function validateAndSelectCurrentCommanderFile(file) {
    const errEl = document.getElementById('curr-cmd-upload-error');
    if (errEl) errEl.style.display = 'none';

    if (!file) return;

    const validTypes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!validTypes.includes(file.type.toLowerCase())) {
        if (errEl) {
            errEl.textContent = 'Invalid file type. Please choose a JPG, PNG or WEBP image.';
            errEl.style.display = 'block';
        }
        return;
    }

    if (file.size > 15 * 1024 * 1024) {
        if (errEl) {
            errEl.textContent = 'Selected image is too large. Maximum file size is 15MB.';
            errEl.style.display = 'block';
        }
        return;
    }

    selectedCurrentCommanderFile = file;

    const promptEl = document.getElementById('curr-cmd-dropzone-prompt');
    const prevContainer = document.getElementById('curr-cmd-preview-container');
    const prevImg = document.getElementById('curr-cmd-preview-img');
    const prevName = document.getElementById('curr-cmd-preview-name');
    const prevSize = document.getElementById('curr-cmd-preview-size');

    if (promptEl) promptEl.style.display = 'none';
    if (prevName) prevName.textContent = file.name;
    if (prevSize) prevSize.textContent = formatCmdFileSize(file.size);

    const reader = new FileReader();
    reader.onload = (event) => {
        if (prevImg) prevImg.src = event.target.result;
        if (prevContainer) prevContainer.style.display = 'flex';
    };
    reader.readAsDataURL(file);
}

function submitAddCurrentCommander(event) {
    if (event) event.preventDefault();

    if (!currentUser || currentUser.role !== 'instituteadmin') {
        showToast('Access denied: Only Institute Administrators can upload commander portraits.', 'error');
        closeAddCurrentCommanderModal();
        return;
    }

    const errEl = document.getElementById('curr-cmd-upload-error');
    if (!selectedCurrentCommanderFile) {
        if (errEl) {
            errEl.textContent = 'Please choose a commander portrait image to upload.';
            errEl.style.display = 'block';
        }
        return;
    }

    const submitBtn = document.getElementById('curr-cmd-modal-submit-btn');
    const submitText = document.getElementById('curr-cmd-modal-submit-text');
    const cancelBtn = document.getElementById('curr-cmd-modal-cancel-btn');
    const progContainer = document.getElementById('curr-cmd-upload-progress');
    const progBar = document.getElementById('curr-cmd-upload-bar');
    const progPercent = document.getElementById('curr-cmd-upload-percent');

    if (submitBtn) submitBtn.disabled = true;
    if (cancelBtn) cancelBtn.disabled = true;
    if (submitText) submitText.textContent = 'Uploading...';
    if (progContainer) progContainer.style.display = 'block';
    if (progBar) progBar.style.width = '0%';
    if (progPercent) progPercent.textContent = '0%';
    if (errEl) errEl.style.display = 'none';

    const formData = new FormData();
    formData.append('image', selectedCurrentCommanderFile);
    formData.append('title', 'Current Commander of Officers Training College');
    formData.append('sub_title', 'Officers Training College, AMC Centre and College, Lucknow');

    const xhr = new XMLHttpRequest();
    xhr.open('POST', '/api/current-commanders/upload', true);
    const cmdUploadToken = csrfToken || sessionStorage.getItem('ek_csrf_token') || '';
    if (cmdUploadToken) {
        xhr.setRequestHeader('X-CSRF-Token', cmdUploadToken);
    }

    xhr.upload.onprogress = (e) => {
        if (e.lengthComputable) {
            const percent = Math.round((e.loaded / e.total) * 100);
            if (progBar) progBar.style.width = percent + '%';
            if (progPercent) progPercent.textContent = percent + '%';
        }
    };

    xhr.onload = () => {
        let resp = null;
        try {
            resp = JSON.parse(xhr.responseText);
        } catch (ex) {
            resp = null;
        }

        if (xhr.status >= 200 && xhr.status < 300 && resp && resp.status === 'success') {
            if (progBar) progBar.style.width = '100%';
            if (progPercent) progPercent.textContent = '100%';

            if (resp.commander) {
                allCurrentCommanders.push(resp.commander);
            }

            renderCurrentCommandersTrack();
            showToast(resp.message || 'Current commander portrait added successfully', 'success');
            closeAddCurrentCommanderModal();
        } else {
            const msg = (resp && resp.message) ? resp.message : ('Upload failed (HTTP ' + xhr.status + ')');
            if (errEl) {
                errEl.textContent = msg;
                errEl.style.display = 'block';
            }
            showToast(msg, 'error');
        }

        if (submitBtn) submitBtn.disabled = false;
        if (cancelBtn) cancelBtn.disabled = false;
        if (submitText) submitText.textContent = 'Add Commander';
    };

    xhr.onerror = () => {
        const msg = 'Network connection error while uploading commander image.';
        if (errEl) {
            errEl.textContent = msg;
            errEl.style.display = 'block';
        }
        showToast(msg, 'error');
        if (submitBtn) submitBtn.disabled = false;
        if (cancelBtn) cancelBtn.disabled = false;
        if (submitText) submitText.textContent = 'Add Commander';
    };

    xhr.send(formData);
}

// Current Commander Delete functions
function openDeleteCurrentCommanderModal() {
    if (!currentUser || currentUser.role !== 'instituteadmin') {
        showToast('Access restricted: Only Institute Administrators can delete commander portraits.', 'error');
        return;
    }
    const modal = document.getElementById('modal-delete-current-commander');
    if (modal) {
        renderDeleteCurrentCommanderGrid();
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
    }
}

function closeDeleteCurrentCommanderModal() {
    const modal = document.getElementById('modal-delete-current-commander');
    if (modal) modal.style.display = 'none';
    updateBodyScrollState();
}

function handleCurrentCommanderDeleteModalOverlayClick(e) {
    if (e.target.id === 'modal-delete-current-commander') {
        closeDeleteCurrentCommanderModal();
    }
}

function renderDeleteCurrentCommanderGrid() {
    const grid = document.getElementById('curr-cmd-delete-grid');
    if (!grid) return;
    if (!allCurrentCommanders || allCurrentCommanders.length === 0) {
        grid.innerHTML = '<div style="grid-column: 1/-1; text-align: center; padding: 2rem; color: var(--text-muted);">No current commander portraits found.</div>';
        return;
    }
    let html = '';
    allCurrentCommanders.forEach((cmd, idx) => {
        const title = esc(cmd.title || `Commander #${cmd.id}`);
        const isCustom = cmd.type === 'custom';
        const typeBadge = isCustom ? '<span style="font-size:0.65rem; background:rgba(212,175,55,0.2); color:#f3d779; padding:2px 6px; border-radius:4px; font-weight:700;">Uploaded</span>' : '';
        html += `
            <div style="background: rgba(255,255,255,0.03); border: 1px solid var(--border-color, rgba(255,255,255,0.1)); border-radius: 8px; padding: 0.5rem; display: flex; flex-direction: column; align-items: center; text-align: center; gap: 0.4rem;">
                <div style="width: 100%; aspect-ratio: 3/4; overflow: hidden; border-radius: 6px; background: #000;">
                    <img src="${esc(cmd.image_url)}" alt="${title}" style="width: 100%; height: 100%; object-fit: cover;" onerror="this.onerror=null;this.style.opacity='0.2';">
                </div>
                ${typeBadge}
                <div style="font-size: 0.72rem; font-weight: 700; color: var(--text-main); line-height: 1.2; max-height: 2.4em; overflow: hidden; text-overflow: ellipsis; width: 100%;">
                    ${title}
                </div>
                <button type="button" class="btn-slider-ctrl btn-slider-delete" style="width: 100%; justify-content: center; padding: 0.3rem 0.4rem; font-size: 0.72rem;" onclick="executeDeleteCurrentCommander(${idx})">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                    <span>Delete</span>
                </button>
            </div>
        `;
    });
    grid.innerHTML = html;
}

async function executeDeleteCurrentCommander(index) {
    if (!currentUser || currentUser.role !== 'instituteadmin') {
        showToast('Access denied: Only Institute Administrators can delete commander portraits.', 'error');
        return;
    }
    const cmd = allCurrentCommanders[index];
    if (!cmd) return;
    const name = cmd.title || `Commander #${cmd.id}`;
    if (!confirm(`Are you sure you want to delete "${name}" from the Current Commanders?`)) {
        return;
    }
    try {
        const payload = {
            id: cmd.id,
            db_id: cmd.db_id || 0,
            base_id: cmd.base_id || (cmd.type === 'base' ? cmd.id : 0),
            type: cmd.type || 'base'
        };
        const token = csrfToken || sessionStorage.getItem('ek_csrf_token') || '';
        const res = await fetch('/api/current-commanders/delete', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': token
            },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (res.ok && data.status === 'success') {
            showToast(data.message || 'Current commander portrait deleted successfully', 'success');
            await fetchCurrentCommandersList();
            renderCurrentCommandersTrack();
            renderDeleteCurrentCommanderGrid();
            const lbModal = document.getElementById('commander-lightbox-modal');
            if (lbModal && lbModal.style.display !== 'none' && activeCommanderLightboxMode === 'current') {
                closeCommanderLightbox();
            }
        } else {
            showToast(data.message || 'Failed to delete portrait', 'error');
        }
    } catch (err) {
        console.error('Error deleting current commander portrait:', err);
        showToast('Network error while deleting commander portrait', 'error');
    }
}

// Global key controls for lightbox & modals
window.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        const cmdDetailsModal = document.getElementById('modal-current-commander-details');
        if (cmdDetailsModal && cmdDetailsModal.style.display === 'flex') {
            closeCurrentCommanderDetails();
            updateBodyScrollState();
            return;
        }
        const editBioModal = document.getElementById('modal-edit-current-commander-bio');
        if (editBioModal && editBioModal.style.display === 'flex') {
            closeEditCurrentCommanderBioModal();
            updateBodyScrollState();
            return;
        }
        const lbModal = document.getElementById('commander-lightbox-modal');
        if (lbModal && (lbModal.style.display === 'flex' || lbModal.classList.contains('visible'))) {
            closeCommanderLightbox();
            updateBodyScrollState();
            return;
        }
        const delModal = document.getElementById('modal-delete-commander');
        if (delModal && delModal.style.display === 'flex') {
            closeDeleteCommanderModal();
            return;
        }
        const currDelModal = document.getElementById('modal-delete-current-commander');
        if (currDelModal && currDelModal.style.display === 'flex') {
            closeDeleteCurrentCommanderModal();
            return;
        }
        const openModals = document.querySelectorAll('.modal-overlay.visible');
        if (openModals.length > 0) {
            const topModal = openModals[openModals.length - 1];
            if (topModal.id === 'modal-add-commander') {
                closeAddCommanderModal();
            } else if (topModal.id === 'modal-delete-commander') {
                closeDeleteCommanderModal();
            } else if (topModal.id === 'modal-add-current-commander') {
                closeAddCurrentCommanderModal();
            } else if (topModal.id === 'modal-delete-current-commander') {
                closeDeleteCurrentCommanderModal();
            } else if (topModal.id === 'modal-wifi-security') {
                closeWifiSecurityModal();
            } else {
                closeModal(topModal.id);
            }
            updateBodyScrollState();
        }
    } else {
        const modal = document.getElementById('commander-lightbox-modal');
        if (modal && modal.style.display === 'flex') {
            if (e.key === 'ArrowLeft') navigateCommanderLightbox(-1);
            else if (e.key === 'ArrowRight') navigateCommanderLightbox(1);
        }
    }
});

// Auto-boot slider on document readiness
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initCommandersSlider);
} else {
    initCommandersSlider();
}

// ============================================================
// WI-FI AIR-GAP SECURITY GUARD MODAL & ADMIN CONTROLS
// ============================================================
async function openWifiSecurityModal() {
    const modal = document.getElementById('modal-wifi-security');
    if (!modal) return;
    modal.classList.add('visible');
    document.body.style.overflow = 'hidden';
    await refreshWifiSecurityModal();
}

function closeWifiSecurityModal() {
    const modal = document.getElementById('modal-wifi-security');
    if (!modal) return;
    modal.classList.remove('visible');
    updateBodyScrollState();
}

async function refreshWifiSecurityModal() {
    const badgeEl = document.getElementById('wifi-modal-status-badge');
    const authSsidEl = document.getElementById('wifi-modal-auth-ssid');
    const currSsidEl = document.getElementById('wifi-modal-curr-ssid');
    const subnetEl = document.getElementById('wifi-modal-auth-subnet');
    const gwEl = document.getElementById('wifi-modal-gateway');

    try {
        const res = await fetch('/api/wifi-status');
        const json = await res.json();
        if (json.status === 'success' && json.data) {
            const d = json.data;
            if (badgeEl) {
                if (!d.is_enabled) {
                    badgeEl.className = 'wifi-guard-status-badge unlocked';
                    badgeEl.textContent = 'BYPASS / INACTIVE';
                } else if (!d.is_locked) {
                    badgeEl.className = 'wifi-guard-status-badge unlocked';
                    badgeEl.textContent = 'DISCOVERY MODE';
                } else if (!d.allowed) {
                    badgeEl.className = 'wifi-guard-status-badge violation';
                    badgeEl.textContent = 'VIOLATION / LOCKED';
                } else {
                    badgeEl.className = 'wifi-guard-status-badge active';
                    badgeEl.textContent = 'ACTIVE & LOCKED';
                }
            }

            if (authSsidEl) authSsidEl.textContent = d.authorized_ssid || '(Auto-Discovery)';
            if (currSsidEl) currSsidEl.textContent = d.current_ssid || '(Host not reported)';
            if (subnetEl) subnetEl.textContent = d.authorized_subnet || '(Any Subnet)';
            if (gwEl) gwEl.textContent = d.current_gateway || d.authorized_gateway || '--';

            const inSsid = document.getElementById('wifi-input-ssid');
            const inSub = document.getElementById('wifi-input-subnet');
            const inGw = document.getElementById('wifi-input-gateway');
            if (inSsid && d.authorized_ssid) inSsid.value = d.authorized_ssid;
            if (inSub && d.authorized_subnet) inSub.value = d.authorized_subnet;
            if (inGw && d.authorized_gateway) inGw.value = d.authorized_gateway;
        }
    } catch (e) {
        console.error('Failed to load Wi-Fi config:', e);
    }
}

async function triggerAutoLockWifi() {
    const csrfToken = sessionStorage.getItem('ek_csrf_token') || '';
    try {
        const res = await fetch('/api/wifi-lock-config', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify({
                sub_action: 'auto_lock',
                csrf_token: csrfToken
            })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast(data.message || 'Application locked to current Wi-Fi network.', 'success');
            await refreshWifiSecurityModal();
        } else {
            showToast(data.message || 'Auto-lock failed', 'error');
        }
    } catch (e) {
        showToast('Communication error during Wi-Fi auto-lock', 'error');
    }
}

async function triggerUnlockWifi() {
    const csrfToken = sessionStorage.getItem('ek_csrf_token') || '';
    try {
        const res = await fetch('/api/wifi-lock-config', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify({
                sub_action: 'unlock',
                csrf_token: csrfToken
            })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast('Wi-Fi lock released. Application in discovery mode.', 'success');
            await refreshWifiSecurityModal();
        } else {
            showToast(data.message || 'Unlock failed', 'error');
        }
    } catch (e) {
        showToast('Communication error during Wi-Fi unlock', 'error');
    }
}

async function submitManualWifiConfig(e) {
    if (e) e.preventDefault();
    const csrfToken = sessionStorage.getItem('ek_csrf_token') || '';
    const ssid = document.getElementById('wifi-input-ssid')?.value.trim() || '';
    const subnet = document.getElementById('wifi-input-subnet')?.value.trim() || '';
    const gateway = document.getElementById('wifi-input-gateway')?.value.trim() || '';

    try {
        const res = await fetch('/api/wifi-lock-config', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify({
                sub_action: 'update_manual',
                authorized_ssid: ssid,
                authorized_subnet: subnet,
                authorized_gateway: gateway,
                csrf_token: csrfToken
            })
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast('Wi-Fi security policy updated successfully.', 'success');
            await refreshWifiSecurityModal();
        } else {
            showToast(data.message || 'Failed to update policy', 'error');
        }
    } catch (e) {
        showToast('Communication error while updating policy', 'error');
    }
}

// ============================================================
// ORGANIZATION TREE MODAL (Home Page)
// ============================================================
function orgTreeAvatarSvg(initials, bgHex) {
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="80" height="96" viewBox="0 0 80 96">
        <defs><linearGradient id="g" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#1e40af"/><stop offset="100%" stop-color="${bgHex || '#0f172a'}"/></linearGradient></defs>
        <rect width="80" height="96" fill="url(#g)"/>
        <circle cx="40" cy="34" r="16" fill="#e2e8f0"/>
        <path d="M14 92c2-18 14-26 26-26s24 8 26 26z" fill="#1e293b"/>
        <rect x="26" y="70" width="28" height="6" rx="2" fill="#f59e0b" opacity="0.85"/>
        <text x="40" y="39" text-anchor="middle" font-family="Arial,sans-serif" font-size="11" font-weight="700" fill="#0f172a">${initials}</text>
    </svg>`;
    return 'data:image/svg+xml;utf8,' + encodeURIComponent(svg);
}

let orgTreeUploadedImages = {};
let orgTreeNodesData = [];
let activeOrgTreeUploadNodeKey = '';

function getInitialsFromName(name) {
    const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
    if (parts.length === 0) return 'OT';
    if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
    return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

function renderOrgTreePhotoBox(nodeKey, name, initials, avatarBg, w, h) {
    const uploadedUrl = orgTreeUploadedImages[nodeKey] || '';
    const imgSrc = uploadedUrl || orgTreeAvatarSvg(initials, avatarBg);
    const isInstAdmin = !!(currentUser && currentUser.role === 'instituteadmin');
    const controlsHtml = isInstAdmin ? `
        <div class="org-tree-photo-actions" style="position:absolute; top:3px; right:3px; display:flex; gap:2px; z-index:2;">
            <button type="button" onclick="triggerOrgTreeImageUpload('${nodeKey}', event)" title="Upload Photo" aria-label="Upload Photo"
                style="width:20px; height:20px; border-radius:3px; border:1px solid rgba(255,255,255,0.6); background:rgba(15,23,42,0.85); color:#fde047; font-size:10px; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; padding:0;">&#128247;</button>
            <button type="button" onclick="deleteOrgTreeImage('${nodeKey}', event)" title="Delete Entry" aria-label="Delete Entry"
                style="width:20px; height:20px; border-radius:3px; border:1px solid rgba(255,255,255,0.6); background:rgba(185,28,28,0.9); color:#fff; font-size:11px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; padding:0; line-height:1;">&times;</button>
        </div>
    ` : '';
    return `
        <div class="org-tree-photo-box" style="position:relative; width:${w}px; height:${h}px; overflow:hidden;">
            <img src="${esc(imgSrc)}" alt="${esc(name)}" style="width:100%; height:100%; object-fit:cover; display:block;">
            ${controlsHtml}
        </div>
    `;
}

function renderOrgTreeNode(nodeKey, name, role, cardClass, initials, avatarBg) {
    return `
        <div style="display:flex; flex-direction:column; align-items:center;">
            ${renderOrgTreePhotoBox(nodeKey, name, initials, avatarBg, 96, 108)}
            <div class="${cardClass}" style="margin-top:4px; padding:4px 12px; text-align:center; min-width:178px;">
                <div style="font-size:0.78rem; font-weight:700; line-height:1.2;">${esc(name)}</div>
                <div class="org-tree-role-text" style="font-size:0.68rem; font-weight:700; letter-spacing:0.4px; margin-top:1px;">${esc(role)}</div>
            </div>
        </div>
    `;
}

function renderOrgTreeContents() {
    const container = document.getElementById('org-tree-container');
    if (!container) return;

    const defaultNodes = [
        { node_key: 'comdt', name: 'Maj Gen Parag A Deshmukh', designation: 'COMDT & CI', branch: 'TOP', wing: '' },
        { node_key: 'dy_comdt', name: 'Brig Bhushan Asthana', designation: 'DY COMDT & SI', branch: 'TOP', wing: '' },
        { node_key: 'ds_cord', name: 'Col Sanjeev Bajpayee', designation: 'DS CORD', branch: 'TRG', wing: '' },
        { node_key: 'adjt', name: 'Maj Tariq Ahmad', designation: 'ADJT', branch: 'ADM', wing: '' },
        { node_key: 'sr_1', name: 'Col R. K. Verma', designation: 'SR INSTRUCTOR', branch: 'TRG', wing: 'SR TRG WING' },
        { node_key: 'sr_2', name: 'Lt Col S. Nair', designation: 'INSTRUCTOR', branch: 'TRG', wing: 'SR TRG WING' },
        { node_key: 'jrc_1', name: 'Lt Col A. Kulkarni', designation: 'WING CDR', branch: 'TRG', wing: 'JR C WING' },
        { node_key: 'jrc_2', name: 'Maj P. Sharma', designation: 'DS', branch: 'TRG', wing: 'JR C WING' },
        { node_key: 'basic_1', name: 'Lt Col M. Joshi', designation: 'WING CDR', branch: 'TRG', wing: 'BASIC TRG WING' },
        { node_key: 'basic_2', name: 'Maj N. Rao', designation: 'DS', branch: 'TRG', wing: 'BASIC TRG WING' },
        { node_key: 'mns_1', name: 'Col K. Menon', designation: 'MNS WING CDR', branch: 'TRG', wing: 'MNS TRG WING' },
        { node_key: 'mns_2', name: 'Lt Col R. Das', designation: 'INSTRUCTOR', branch: 'TRG', wing: 'MNS TRG WING' },
        { node_key: 'it_1', name: 'Maj V. Kapoor', designation: 'OIC IT WING', branch: 'TRG', wing: 'IT WING' },
        { node_key: 'jrldr_1', name: 'Maj D. Chauhan', designation: 'OIC JR LDR', branch: 'TRG', wing: 'JR LDR WING' },
        { node_key: 'hlth_1', name: 'Lt Col H. Pillai', designation: 'OIC HLTH TRG', branch: 'TRG', wing: 'HLTH TRG WING' }
    ];

    const nodes = (Array.isArray(orgTreeNodesData) && orgTreeNodesData.length > 0) ? orgTreeNodesData : defaultNodes;
    const nodeNumMap = new Map();
    nodes.forEach((n, idx) => {
        const num = (n.sort_order && Number(n.sort_order) > 0) ? Number(n.sort_order) : (idx + 1);
        nodeNumMap.set(n.node_key, num);
    });
    const topNodes = nodes.filter(n => (n.branch || '').toUpperCase() === 'TOP');
    const trgHead = nodes.find(n => (n.branch || '').toUpperCase() === 'TRG' && !(n.wing || '').trim());
    const admHead = nodes.find(n => (n.branch || '').toUpperCase() === 'ADM' && !(n.wing || '').trim());

    const wingMap = new Map();
    nodes.filter(n => (n.wing || '').trim() !== '').forEach(n => {
        const wName = String(n.wing).trim();
        if (!wingMap.has(wName)) wingMap.set(wName, []);
        wingMap.get(wName).push({
            key: n.node_key,
            num: nodeNumMap.get(n.node_key) || '',
            name: n.name,
            role: n.designation,
            init: getInitialsFromName(n.name)
        });
    });
    const wings = Array.from(wingMap.entries()).map(([title, officers]) => ({ title, officers }));

    const wingsHtml = wings.map((w, idx) => {
        const isFirst = idx === 0;
        const isLast = idx === wings.length - 1;
        const officersHtml = w.officers.map((o, oIdx) => {
            const multi = w.officers.length > 1;
            const oFirst = oIdx === 0;
            const oLast = oIdx === w.officers.length - 1;
            return `
                <div style="display:flex; flex-direction:column; align-items:center; width:108px; flex-shrink:0; position:relative;">
                    ${multi ? `<div style="position:relative; width:100%; height:11px;">
                        <div class="org-tree-line" style="position:absolute; top:0; left:${oFirst ? '50%' : '0'}; right:${oLast ? '50%' : '0'}; height:2px;"></div>
                        <div class="org-tree-line" style="position:absolute; top:0; left:50%; transform:translateX(-50%); width:2px; height:11px;"></div>
                    </div>` : ''}
                    <div style="padding:0 3px; display:flex; flex-direction:column; align-items:center; width:100%; box-sizing:border-box;">
                        ${renderOrgTreePhotoBox(o.key, o.name, o.init, '#1e293b', 84, 96)}
                        <div class="org-tree-officer-card" style="margin-top:3px; padding:3px 4px; text-align:center; width:100%; box-sizing:border-box;">
                            <div style="font-size:0.66rem; font-weight:700; line-height:1.15; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">${esc(o.name)}</div>
                            <div class="org-tree-role-text" style="font-size:0.58rem; font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">${esc(o.role)}</div>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        return `
            <div style="display:flex; flex-direction:column; align-items:center; position:relative;">
                ${wings.length > 1 ? `<div style="position:relative; width:100%; height:14px;">
                    <div class="org-tree-line" style="position:absolute; top:0; left:${isFirst ? '50%' : '0'}; right:${isLast ? '50%' : '0'}; height:2px;"></div>
                    <div class="org-tree-line" style="position:absolute; top:0; left:50%; transform:translateX(-50%); width:2px; height:14px;"></div>
                </div>` : '<div class="org-tree-line" style="width:2px; height:14px;"></div>'}
                <div style="padding:0 6px; display:flex; flex-direction:column; align-items:center;">
                    <div class="org-tree-wing-pill" style="padding:4px 10px; font-size:0.71rem; font-weight:800; letter-spacing:0.3px; text-align:center; white-space:nowrap;">${esc(w.title)}</div>
                    <div class="org-tree-line" style="width:2px; height:10px;"></div>
                    <div style="display:flex; justify-content:center; align-items:flex-start;">
                        ${officersHtml}
                    </div>
                </div>
            </div>
        `;
    }).join('');

    const topHtml = topNodes.map((tn, idx) => {
        const cardCls = idx === 0 ? 'org-tree-card-top1' : 'org-tree-card-top2';
        const avBg = idx === 0 ? '#681320' : '#1e293b';
        return `
            ${renderOrgTreeNode(tn.node_key, tn.name, tn.designation, cardCls, getInitialsFromName(tn.name), avBg)}
            <div class="org-tree-line" style="width:2px; height:12px;"></div>
        `;
    }).join('');

    container.innerHTML = `
        <div style="display:inline-flex; flex-direction:column; align-items:center; min-width:720px; padding-bottom:0.75rem;">
            ${topHtml}
            ${(trgHead || admHead) ? `
            <div style="width:100%; display:grid; grid-template-columns:${(trgHead && admHead) ? '1fr 1fr' : '1fr'}; align-items:start; position:relative;">
                ${(trgHead && admHead) ? `<div class="org-tree-line" style="position:absolute; top:0; left:25%; right:25%; height:2px;"></div>` : ''}
                ${trgHead ? `
                <div style="display:flex; flex-direction:column; align-items:center; position:relative;">
                    <div class="org-tree-line" style="width:2px; height:12px;"></div>
                    <div class="org-tree-branch-pill" style="padding:3px 16px; font-size:0.72rem; font-weight:800;">TRG</div>
                    <div class="org-tree-line" style="width:2px; height:10px;"></div>
                    ${renderOrgTreeNode(trgHead.node_key, trgHead.name, trgHead.designation, 'org-tree-card-branch', getInitialsFromName(trgHead.name), '#1e293b')}
                    ${wings.length > 0 ? `<div class="org-tree-line" style="width:2px; height:14px;"></div>` : ''}
                </div>` : ''}
                ${admHead ? `
                <div style="display:flex; flex-direction:column; align-items:center; position:relative;">
                    <div class="org-tree-line" style="width:2px; height:12px;"></div>
                    <div class="org-tree-branch-pill" style="padding:3px 16px; font-size:0.72rem; font-weight:800;">ADM</div>
                    <div class="org-tree-line" style="width:2px; height:10px;"></div>
                    ${renderOrgTreeNode(admHead.node_key, admHead.name, admHead.designation, 'org-tree-card-branch', getInitialsFromName(admHead.name), '#1e293b')}
                </div>` : ''}
            </div>` : ''}
            ${wings.length > 0 ? `
            <div style="display:flex; justify-content:center; align-items:flex-start;">
                ${wingsHtml}
            </div>` : ''}
        </div>
    `;
}

async function openOrgTreeModal() {
    const modal = document.getElementById('modal-org-tree');
    if (!modal) return;
    renderOrgTreeContents();
    modal.classList.add('visible');
    try {
        const res = await fetch('/api/org-tree?_t=' + Date.now(), { cache: 'no-store' });
        const data = await res.json();
        if (data.status === 'success') {
            orgTreeUploadedImages = data.images || {};
            orgTreeNodesData = Array.isArray(data.nodes) ? data.nodes : [];
            renderOrgTreeContents();
        }
    } catch (e) {}
}
window.openOrgTreeModal = openOrgTreeModal;

async function handleOrgTreeSingleExcelUpload(input) {
    if (!input || !input.files || !input.files[0]) return;
    const file = input.files[0];
    const token = (typeof csrfToken !== 'undefined' && csrfToken) ? csrfToken : (sessionStorage.getItem('ek_csrf_token') || '');
    const fd = new FormData();
    fd.append('file', file);
    if (token) fd.append('csrf_token', token);
    const btn = document.getElementById('btn-upload-org-tree-excel');
    if (btn) btn.disabled = true;
    showToast('Importing Organization Tree from Excel...', 'info');
    try {
        const res = await fetch('/api/org-tree/import', {
            method: 'POST',
            headers: token ? { 'X-CSRF-Token': token } : {},
            body: fd,
            cache: 'no-store'
        });
        const data = await res.json();
        if (data.status === 'success') {
            showToast(data.message || 'Organization tree updated', 'success');
            const freshRes = await fetch('/api/org-tree?_t=' + Date.now(), { cache: 'no-store' });
            const freshData = await freshRes.json();
            if (freshData.status === 'success') {
                orgTreeUploadedImages = freshData.images || {};
                orgTreeNodesData = Array.isArray(freshData.nodes) ? freshData.nodes : [];
                renderOrgTreeContents();
            } else {
                await openOrgTreeModal();
            }
        } else {
            showToast(data.message || 'Failed to import organization tree', 'error');
        }
    } catch (e) {
        showToast('Import error: ' + e.message, 'error');
    } finally {
        if (btn) btn.disabled = false;
        input.value = '';
    }
}
window.handleOrgTreeSingleExcelUpload = handleOrgTreeSingleExcelUpload;

function triggerOrgTreeImageUpload(nodeKey, ev) {
    if (ev) ev.stopPropagation();
    activeOrgTreeUploadNodeKey = nodeKey;
    const node = (Array.isArray(orgTreeNodesData) ? orgTreeNodesData : []).find(n => n.node_key === nodeKey);
    const keyInp = document.getElementById('org-tree-edit-node-key');
    const nameInp = document.getElementById('org-tree-edit-name');
    const desigInp = document.getElementById('org-tree-edit-designation');
    const photoInp = document.getElementById('org-tree-edit-photo');
    if (keyInp) keyInp.value = nodeKey;
    if (nameInp) nameInp.value = node ? (node.name || '') : '';
    if (desigInp) desigInp.value = node ? (node.designation || '') : '';
    if (photoInp) photoInp.value = '';
    const modal = document.getElementById('modal-org-tree-edit-node');
    if (modal) {
        modal.classList.add('visible');
        if (nameInp) setTimeout(() => nameInp.focus(), 20);
        return;
    }
    const inp = document.getElementById('org-tree-file-input');
    if (inp) {
        inp.value = '';
        inp.click();
    }
}
window.triggerOrgTreeImageUpload = triggerOrgTreeImageUpload;

function closeOrgTreeEditNodeModal() {
    const modal = document.getElementById('modal-org-tree-edit-node');
    if (modal) modal.classList.remove('visible');
}
window.closeOrgTreeEditNodeModal = closeOrgTreeEditNodeModal;

async function submitOrgTreeEditNode(e) {
    if (e) e.preventDefault();
    const nodeKey = (document.getElementById('org-tree-edit-node-key') || {}).value || activeOrgTreeUploadNodeKey;
    const nameVal = ((document.getElementById('org-tree-edit-name') || {}).value || '').trim();
    const desigVal = ((document.getElementById('org-tree-edit-designation') || {}).value || '').trim();
    const photoInp = document.getElementById('org-tree-edit-photo');
    const file = (photoInp && photoInp.files && photoInp.files[0]) ? photoInp.files[0] : null;
    if (!nodeKey || !nameVal) {
        showToast('Officer name is required', 'error');
        return;
    }
    if (file && file.size > 15 * 1024 * 1024) {
        showToast('Image exceeds 15MB limit', 'error');
        return;
    }
    const token = (typeof csrfToken !== 'undefined' && csrfToken) ? csrfToken : (sessionStorage.getItem('ek_csrf_token') || '');
    const fd = new FormData();
    fd.append('node_key', nodeKey);
    fd.append('name', nameVal);
    fd.append('designation', desigVal);
    if (file) fd.append('image', file);
    if (token) fd.append('csrf_token', token);
    const btn = document.getElementById('btn-save-org-tree-node');
    if (btn) btn.disabled = true;
    try {
        const res = await fetch('/api/org-tree/upload', {
            method: 'POST',
            headers: token ? { 'X-CSRF-Token': token } : {},
            body: fd
        });
        const data = await res.json();
        if (data.status === 'success') {
            if (Array.isArray(orgTreeNodesData)) {
                const target = orgTreeNodesData.find(n => n.node_key === nodeKey);
                if (target) {
                    target.name = nameVal;
                    target.designation = desigVal;
                }
            }
            if (data.image_url) {
                orgTreeUploadedImages[nodeKey] = data.image_url;
            }
            renderOrgTreeContents();
            closeOrgTreeEditNodeModal();
            showToast(data.message || 'Organization tree entry updated', 'success');
        } else {
            showToast(data.message || 'Failed to update entry', 'error');
        }
    } catch (err) {
        showToast('Update error: ' + err.message, 'error');
    } finally {
        if (btn) btn.disabled = false;
    }
}
window.submitOrgTreeEditNode = submitOrgTreeEditNode;

async function handleOrgTreeImageSelected(input) {
    if (!input.files || !input.files[0] || !activeOrgTreeUploadNodeKey) return;
    const file = input.files[0];
    if (file.size > 15 * 1024 * 1024) {
        showToast('Image exceeds 15MB limit', 'error');
        return;
    }
    const token = (typeof csrfToken !== 'undefined' && csrfToken) ? csrfToken : (sessionStorage.getItem('ek_csrf_token') || '');
    const fd = new FormData();
    fd.append('node_key', activeOrgTreeUploadNodeKey);
    fd.append('image', file);
    if (token) fd.append('csrf_token', token);
    try {
        const res = await fetch('/api/org-tree/upload', {
            method: 'POST',
            headers: token ? { 'X-CSRF-Token': token } : {},
            body: fd
        });
        const data = await res.json();
        if (data.status === 'success' && data.image_url) {
            orgTreeUploadedImages[activeOrgTreeUploadNodeKey] = data.image_url;
            renderOrgTreeContents();
            showToast('Organization tree photo uploaded', 'success');
        } else {
            showToast(data.message || 'Failed to upload photo', 'error');
        }
    } catch (e) {
        showToast('Upload error: ' + e.message, 'error');
    }
}
window.handleOrgTreeImageSelected = handleOrgTreeImageSelected;

async function deleteOrgTreeImage(nodeKey, ev) {
    if (ev) ev.stopPropagation();
    const token = (typeof csrfToken !== 'undefined' && csrfToken) ? csrfToken : (sessionStorage.getItem('ek_csrf_token') || '');
    try {
        const res = await fetch('/api/org-tree/delete', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                ...(token ? { 'X-CSRF-Token': token } : {})
            },
            body: JSON.stringify({ node_key: nodeKey, csrf_token: token })
        });
        const data = await res.json();
        if (data.status === 'success') {
            delete orgTreeUploadedImages[nodeKey];
            if (Array.isArray(orgTreeNodesData)) {
                orgTreeNodesData = orgTreeNodesData.filter(n => n.node_key !== nodeKey);
            }
            renderOrgTreeContents();
            showToast(data.message || 'Organization tree entry removed', 'success');
        } else {
            showToast(data.message || 'Failed to delete photo', 'error');
        }
    } catch (e) {
        showToast('Delete error: ' + e.message, 'error');
    }
}
window.deleteOrgTreeImage = deleteOrgTreeImage;


