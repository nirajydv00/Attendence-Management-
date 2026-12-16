(() => {
    const sidebar = document.getElementById('app-sidebar');
    const toggle = document.querySelector('[data-nav-toggle]');
    const closeControls = document.querySelectorAll('[data-nav-close]');
    const mobileNavigation = window.matchMedia('(max-width: 820px)');

    if (!sidebar || !toggle) {
        return;
    }

    const setNavigationOpen = (open) => {
        const isMobile = mobileNavigation.matches;
        const isOpen = open && isMobile;
        document.body.classList.toggle('nav-open', isOpen);
        sidebar.inert = isMobile && !isOpen;
        if (isMobile) {
            sidebar.setAttribute('aria-hidden', String(!isOpen));
        } else {
            sidebar.removeAttribute('aria-hidden');
        }
        toggle.setAttribute('aria-expanded', String(isOpen));
        toggle.setAttribute('aria-label', isOpen ? 'Close navigation' : 'Open navigation');
        if (isOpen) {
            sidebar.querySelector('.sidebar-close')?.focus();
        }
    };

    setNavigationOpen(false);

    toggle.addEventListener('click', () => {
        setNavigationOpen(!document.body.classList.contains('nav-open'));
    });

    closeControls.forEach((control) => {
        control.addEventListener('click', () => {
            setNavigationOpen(false);
            toggle.focus();
        });
    });

    sidebar.querySelectorAll('a').forEach((link) => {
        link.addEventListener('click', () => {
            if (mobileNavigation.matches) {
                setNavigationOpen(false);
            }
        });
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && document.body.classList.contains('nav-open')) {
            setNavigationOpen(false);
            toggle.focus();
        }
    });

    mobileNavigation.addEventListener('change', () => setNavigationOpen(false));

    document.querySelectorAll('[data-table-search]').forEach((input) => {
        const table = document.querySelector(input.dataset.tableSearch);
        const count = document.getElementById(input.getAttribute('aria-describedby'));

        if (!table) {
            return;
        }

        const rows = Array.from(table.querySelectorAll('tbody tr[data-search-row]'));
        const updateRows = () => {
            const query = input.value.trim().toLocaleLowerCase();
            let visibleCount = 0;

            rows.forEach((row) => {
                const searchText = row.dataset.searchText || row.textContent;
                const matches = searchText.toLocaleLowerCase().includes(query);
                row.hidden = !matches;
                if (matches) {
                    visibleCount += 1;
                }
            });

            if (count) {
                count.textContent = query === ''
                    ? `${visibleCount} students`
                    : `${visibleCount} of ${rows.length} students shown`;
            }
        };

        input.addEventListener('input', updateRows);
    });
})();
