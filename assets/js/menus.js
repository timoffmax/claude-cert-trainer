// Header menus (<details data-menu>): they open and close without JS. This script only adds the usual menu manners:
// a press outside an open menu closes it, Escape inside an open menu (or with the focus on no element) closes it and
// moves the focus back to its summary, and opening one menu closes the others.
(() => {
    const MENU_SELECTOR = 'details[data-menu]';
    const SUMMARY_SELECTOR = 'summary';
    const ESCAPE = 'Escape';

    const menus = () => [...document.querySelectorAll(MENU_SELECTOR)];

    const closeAll = (except) => {
        const all = menus();
        all.forEach((menu) => {
            if ((menu !== except) && menu.open) {
                menu.open = false;
            }
        });
    };

    const onPointerDown = (event) => {
        const all = menus();
        const inside = all.find((menu) => menu.contains(event.target));
        closeAll(inside ?? null);
    };

    // Escape acts only when the focus (or the key event) is inside the open menu, or on no element (a clicked summary
    // gets no focus in Safari), so it never takes the focus away from a field or a dialog elsewhere on the page.
    const hasFocusInside = (menu, event) => {
        const hasFocus = menu.contains(document.activeElement);
        const hasTarget = menu.contains(event.target);

        return hasFocus || hasTarget;
    };

    // Safari and macOS Firefox do not focus a clicked <summary>, so after a click the focus is on no element.
    const hasNoFocus = () => {
        const active = document.activeElement;

        return (null === active) || (document.body === active);
    };

    const onKeyDown = (event) => {
        const all = menus();
        const open = all.find((menu) => menu.open);
        const isEscape = (ESCAPE === event.key) && (undefined !== open);
        const closes = isEscape && (hasFocusInside(open, event) || hasNoFocus());

        if (closes) {
            open.open = false;
            const summary = open.querySelector(SUMMARY_SELECTOR);
            summary.focus();
        }
    };

    const wire = () => {
        const all = menus();
        all.forEach((menu) => {
            menu.addEventListener('toggle', () => {
                if (menu.open) {
                    closeAll(menu);
                }
            });
        });
        document.addEventListener('pointerdown', onPointerDown);
        document.addEventListener('keydown', onKeyDown);
    };

    wire();
})();
