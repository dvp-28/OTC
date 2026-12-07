// Dronacharya LMS - Index redirect logic
function routeFromSession() {
    fetch('/api/session', { cache: 'no-store' }).then(r => r.json()).then(data => {
        if (data.status === 'success' && data.data) {
            if (data.csrf_token) {
                sessionStorage.setItem('ek_csrf_token', data.csrf_token);
            }
            window.location.replace('/portal.html');
        } else {
            window.location.replace('/login.html');
        }
    }).catch(() => {
        window.location.replace('/login.html');
    });
}
document.addEventListener('DOMContentLoaded', routeFromSession);
window.addEventListener('pageshow', routeFromSession);
