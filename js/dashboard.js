/* ==========================================================================
   e-Koperasi - Shared Dashboard Behaviour
   Chrome that exists on both admin_dashboard.php and outlet_dashboard.php.
   Desktop: the toggle collapses the sidebar to icons.
   Phone/tablet (<=900px): the sidebar becomes an off-canvas drawer and the
   same toggle opens/closes it; the dimmed backdrop and Escape close it too.
   Guarded so the file is harmless on any page without a sidebar.
   ========================================================================== */

document.addEventListener('DOMContentLoaded', () => {
    const sidebar = document.getElementById('sidebar');
    const toggleBtn = document.getElementById('sidebarToggle');

    if (!sidebar || !toggleBtn) return;

    const mobileQuery = window.matchMedia('(max-width: 900px)');
    const isMobile = () => mobileQuery.matches;

    function syncToggleState() {
        const expanded = isMobile()
            ? sidebar.classList.contains('mobile-open')
            : !sidebar.classList.contains('collapsed');
        toggleBtn.setAttribute('aria-expanded', String(expanded));
    }

    function closeDrawer() {
        sidebar.classList.remove('mobile-open');
        document.body.classList.remove('nav-open');
        syncToggleState();
    }

    function openDrawer() {
        sidebar.classList.add('mobile-open');
        document.body.classList.add('nav-open');
        syncToggleState();
    }

    toggleBtn.setAttribute('aria-controls', 'sidebar');
    syncToggleState();

    toggleBtn.addEventListener('click', () => {
        if (isMobile()) {
            if (sidebar.classList.contains('mobile-open')) {
                closeDrawer();
            } else {
                openDrawer();
            }
            return;
        }

        sidebar.classList.toggle('collapsed');
        syncToggleState();
    });

    // Clicking the dimmed backdrop (or anywhere outside the drawer) closes it.
    document.addEventListener('click', event => {
        if (!isMobile() || !sidebar.classList.contains('mobile-open')) return;
        if (sidebar.contains(event.target) || toggleBtn.contains(event.target)) return;
        closeDrawer();
    });

    // Following a nav link navigates away; close first so the drawer never
    // stays open if the page is restored from the back/forward cache.
    sidebar.addEventListener('click', event => {
        if (isMobile() && event.target.closest('a')) closeDrawer();
    });

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') closeDrawer();
    });

    // Leaving the mobile breakpoint must not leave a locked body/overlay behind.
    const onBreakpointChange = () => {
        closeDrawer();
        syncToggleState();
    };
    if (mobileQuery.addEventListener) {
        mobileQuery.addEventListener('change', onBreakpointChange);
    } else if (mobileQuery.addListener) {
        mobileQuery.addListener(onBreakpointChange);
    }
});
