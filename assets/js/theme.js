// Theme switch: System (follow the OS), Light or Dark, stored in this browser only (localStorage, never the server).
// Loaded blocking in <head>, so data-theme is set before the first paint; the header switch (one button per choice)
// is wired once the DOM is ready and shown only then (without JS the page follows the OS and shows no switch).
// It also marks <html> js-loading until the window's load event, after every deferred script ran: CSS may hide what a
// deferred script will show (the quiz wizard's other steps) without a flash, and a script that failed leaves no gap.
(() => {
    const STORAGE_KEY = 'claude-cert-trainer-theme';
    const SYSTEM = 'system';
    const LIGHT = 'light';
    const DARK = 'dark';
    const CHOICES = [SYSTEM, LIGHT, DARK];
    const THEME_ATTRIBUTE = 'data-theme';
    const SWITCH_SELECTOR = '[data-theme-switch]';
    const CHOICE_SELECTOR = '[data-theme-choice]';
    const PRESSED_ATTRIBUTE = 'aria-pressed';
    const LOADING_CLASS = 'js-loading';
    const LOAD_EVENT = 'load';
    const root = document.documentElement;

    const readChoice = () => {
        let result = SYSTEM;

        try {
            const stored = window.localStorage.getItem(STORAGE_KEY);

            if (CHOICES.includes(stored)) {
                result = stored;
            }
        } catch (error) {
            // Storage blocked (private mode, disabled cookies): follow the OS.
        }

        return result;
    };

    const storeChoice = (choice) => {
        try {
            if (SYSTEM === choice) {
                window.localStorage.removeItem(STORAGE_KEY);
            }

            if (SYSTEM !== choice) {
                window.localStorage.setItem(STORAGE_KEY, choice);
            }
        } catch (error) {
            // Storage blocked: the choice lasts until the page is left.
        }
    };

    const apply = (choice) => {
        if (SYSTEM === choice) {
            root.removeAttribute(THEME_ATTRIBUTE);
        }

        if (SYSTEM !== choice) {
            root.setAttribute(THEME_ATTRIBUTE, choice);
        }
    };

    const showChoice = (buttons, choice) => {
        buttons.forEach((button) => {
            const isPressed = (choice === button.dataset.themeChoice);
            button.setAttribute(PRESSED_ATTRIBUTE, `${isPressed}`);
        });
    };

    const wire = () => {
        const group = document.querySelector(SWITCH_SELECTOR);

        if (null !== group) {
            const buttons = [...group.querySelectorAll(CHOICE_SELECTOR)];
            const stored = readChoice();
            showChoice(buttons, stored);
            buttons.forEach((button) => {
                button.addEventListener('click', () => {
                    const choice = button.dataset.themeChoice;
                    apply(choice);
                    storeChoice(choice);
                    showChoice(buttons, choice);
                });
            });
            group.hidden = false;
        }
    };

    const endLoading = () => {
        root.classList.remove(LOADING_CLASS);
    };

    const initial = readChoice();
    root.classList.add(LOADING_CLASS);
    apply(initial);
    document.addEventListener('DOMContentLoaded', wire);
    window.addEventListener(LOAD_EVENT, endLoading);
})();
