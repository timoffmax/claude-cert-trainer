// Runs assets/js/menus.js against a fake page with two header menus, then prints which menus are open as JSON.
// Usage: node menus-harness.js SCRIPT STEPS
// STEPS is a comma-separated list: open-a / open-b (the menu opens and fires its toggle event), press-a / press-b /
// press-outside (a pointerdown on that target) and escape-a / escape-b / escape-outside / escape-body / escape-none
// (a keydown of Escape with the focus and the event target there; body is document.body, none is no focused element
// with the event on the document). The output also names the element that got the focus last.
'use strict';

const fs = require('fs');
const vm = require('vm');

const [scriptPath, steps] = process.argv.slice(2);
const documentListeners = {};
let focused = null;

const makeMenu = (name) => {
    const listeners = {};
    const summary = { focus: () => { focused = name; } };
    const menu = {
        name,
        open: false,
        contains: (target) => (name === target),
        querySelector: (selector) => (('summary' === selector) ? summary : null),
        addEventListener: (type, listener) => {
            listeners[type] = [...(listeners[type] ?? []), listener];
        },
        fire: (type) => (listeners[type] ?? []).forEach((listener) => listener()),
    };

    return menu;
};
const menus = { a: makeMenu('a'), b: makeMenu('b') };
const body = { name: 'body' };
const document = {
    activeElement: null,
    body,
    querySelectorAll: (selector) => (('details[data-menu]' === selector) ? Object.values(menus) : []),
    addEventListener: (type, listener) => {
        documentListeners[type] = [...(documentListeners[type] ?? []), listener];
    },
};
const dispatch = (type, event) => (documentListeners[type] ?? []).forEach((listener) => listener(event));

vm.runInNewContext(fs.readFileSync(scriptPath, 'utf8'), { document });

steps.split(',').forEach((step) => {
    const [action, target] = step.split('-');

    if ('open' === action) {
        menus[target].open = true;
        menus[target].fire('toggle');
    }

    if ('press' === action) {
        dispatch('pointerdown', { target });
    }

    if ('escape' === action) {
        const focusTargets = { body, none: null };
        const eventTargets = { body, none: document };
        document.activeElement = (target in focusTargets) ? focusTargets[target] : target;
        const eventTarget = (target in eventTargets) ? eventTargets[target] : target;
        dispatch('keydown', { key: 'Escape', target: eventTarget });
    }
});

process.stdout.write(JSON.stringify({
    open: Object.values(menus).filter((menu) => menu.open).map((menu) => menu.name),
    focused,
}));
