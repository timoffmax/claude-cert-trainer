// Runs assets/js/quiz-wizard.js against a small fake DOM shaped like templates/quiz/new.html.twig, then prints the
// wizard state as JSON.
// Usage: node quiz-wizard-harness.js SCRIPT PAGE STEPS
// PAGE: fresh (training is checked, the length preset 10 not picked), last (fresh, as the user's last setup),
// picked (fresh, with the preset 20 rendered as picked, as a 422 keeps a picked preset), empty (no mode checked, the
// length not picked), server-error (empty, with server errors in the mode group of step 1 and in step 3, as after a
// 422), length-error (fresh, with no preset checked, the length picked, the server's length error and aria-invalid on
// the presets, as after a 422 for 17), no-first-step (fresh, with no data-wizard-first-step), skip-picked (fresh, with
// the "skip doubted questions" box ticked, which is not the default of training), timed-error (fresh, with the timed
// exam's error below the form, as after a 422), topic (fresh, with the domain "agentic_architecture" ticked, as the
// "?topic=" link renders it), topics-error (fresh, with a server error in the domains of step 2), other-exam (fresh,
// for an exam of 70 questions with three domains: the long default and the longest preset are 70) or none (a page
// without a wizard form). The form's data-wizard-first-step is the step the server names: 3 for last, picked,
// length-error and topic, 2 for topics-error, none for no-first-step, else 1.
// STEPS: a comma-separated list, maybe empty: next / back (a click), goto-N (a click on a summary "Change" link),
// change-ROW (a click on the "Change" link of that summary row), hint (a click on the first link of the setup hint),
// indicator-N (a click on the step indicator's item N), check-NAME-VALUE / uncheck-NAME-VALUE (a click on a radio or
// checkbox, a length preset too: it changes and fires change), enter-NAME (Enter in the first input of that name; when
// the keydown is not prevented, the browser's implicit submission follows) and submit (a click on Start).
'use strict';

const fs = require('fs');
const vm = require('vm');

const [scriptPath, page, steps] = process.argv.slice(2);
let focused = null;
let scrolled = null;
let submitCount = 0;

const kebab = (key) => key.replace(/[A-Z]/g, (letter) => `-${letter.toLowerCase()}`);

class Element {
    constructor(tagName, attributes = {}, children = []) {
        this.tagName = tagName.toUpperCase();
        this.attributes = { ...attributes };
        this.children = [];
        this.parent = null;
        this.listeners = {};
        this.classes = new Set();
        this.textContent = '';
        this.checked = ('checked' in this.attributes);
        this.value = this.attributes.value ?? '';
        const element = this;
        this.classList = {
            add: (name) => element.classes.add(name),
            remove: (name) => element.classes.delete(name),
            contains: (name) => element.classes.has(name),
            toggle: (name, force) => (force ? element.classes.add(name) : element.classes.delete(name)),
        };
        this.dataset = new Proxy({}, {
            get: (target, key) => element.attributes[`data-${kebab(String(key))}`],
            set: (target, key, value) => {
                element.attributes[`data-${kebab(String(key))}`] = String(value);

                return true;
            },
        });
        children.forEach((child) => this.append(child));
    }

    append(child) {
        child.parent = this;
        this.children.push(child);
    }

    get hidden() {
        return ('hidden' in this.attributes);
    }

    set hidden(isHidden) {
        if (isHidden) {
            this.attributes.hidden = '';
        }

        if (false === isHidden) {
            delete this.attributes.hidden;
        }
    }

    get id() {
        return this.attributes.id ?? null;
    }

    get name() {
        return this.attributes.name;
    }

    hasAttribute(name) {
        return (name in this.attributes);
    }

    getAttribute(name) {
        return this.attributes[name] ?? null;
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    removeAttribute(name) {
        delete this.attributes[name];
    }

    addEventListener(type, listener) {
        this.listeners[type] = [...(this.listeners[type] ?? []), listener];
    }

    focus() {
        focused = this;
    }

    scrollIntoView(options) {
        scrolled = { id: this.id, block: options?.block ?? null };
    }

    // Compound selectors only: a tag, [attr], [attr="value"] and :checked.
    matches(selector) {
        const tag = selector.match(/^[a-z]+/);
        const attributes = [...selector.matchAll(/\[([\w-]+)(?:="([^"]*)")?\]/g)];
        const tagMatches = (null === tag) || (tag[0].toUpperCase() === this.tagName);
        const attributesMatch = attributes.every(([, name, value]) => ((name in this.attributes) && ((undefined === value) || (value === this.attributes[name]))));
        const checkedMatches = (false === selector.includes(':checked')) || this.checked;

        return tagMatches && attributesMatch && checkedMatches;
    }

    descendants() {
        return this.children.flatMap((child) => [child, ...child.descendants()]);
    }

    querySelectorAll(selector) {
        return this.descendants().filter((element) => element.matches(selector));
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] ?? null;
    }

    closest(selector) {
        let element = this;

        while ((null !== element) && (false === element.matches(selector))) {
            element = element.parent;
        }

        return element;
    }
}

const el = (tagName, attributes = {}, children = []) => new Element(tagName, attributes, children);
const isFresh = ['fresh', 'last', 'picked', 'length-error', 'no-first-step', 'timed-error', 'skip-picked', 'topic', 'topics-error', 'other-exam'].includes(page);
// The server renders another exam: its own length as the long default and the longest preset, and its own domains.
const isOtherExam = ('other-exam' === page);
const EXAM_LENGTH = isOtherExam ? '70' : '60';
// The server renders the domain "agentic_architecture" ticked, as the "?topic=" link does.
const isTopicTicked = ('topic' === page);
// The server renders the "skip doubted questions" box ticked for a training setup: not the default of its mode.
const isSkipDoubtedTicked = ('skip-picked' === page);
const FIRST_STEPS = { last: '3', picked: '3', 'length-error': '3', 'no-first-step': null, topic: '3', 'topics-error': '2' };
const firstStep = (page in FIRST_STEPS) ? FIRST_STEPS[page] : '1';
const isLengthError = ('length-error' === page);
const LENGTH_ERROR = 'Choose one of the offered lengths.';
const LENGTH_PRESETS = ['5', '10', '20', '40', EXAM_LENGTH];
// The preset the server checks: the posted one, none after a refused length, else the default of the fresh setup.
const SERVER_LENGTHS = { picked: '20', 'length-error': null, empty: '10', 'server-error': '10' };
const serverLength = (page in SERVER_LENGTHS) ? SERVER_LENGTHS[page] : '10';
const isLengthPicked = ['picked', 'length-error'].includes(page);
const checkedIf = (isChecked) => (isChecked ? { checked: '' } : {});
const radio = (name, value, data, isChecked) => el('input', { type: 'radio', name, value, 'data-label': value, ...data, ...checkedIf(isChecked) });
const lengthPreset = (value) => el('input', { type: 'radio', name: 'length', value, ...checkedIf(serverLength === value), ...(isLengthError ? { 'aria-invalid': 'true' } : {}) });
const groupError = () => el('p', { 'data-wizard-group-error': '', hidden: '' });
const heading = (number) => el('h2', { id: `heading-${number}`, 'data-wizard-heading': '' });
// A server error shows on its own page ("server-error" unless another one is named).
const serverError = (id, errorPage = 'server-error') => ((errorPage === page) ? [el('p', { id, 'data-wizard-server-error': '' })] : []);
const topicBox = (value, label, isChecked) => el('input', { type: 'checkbox', name: 'topics[]', value, 'data-label': label, ...checkedIf(isChecked) });
const step = (number, attributes, children) => el('section', { id: `setup-step-${number}`, 'data-wizard-step': '', ...attributes }, [heading(number), ...children]);
const summaryRow = (key, gotoStep) => el('div', { 'data-wizard-summary-row': key }, [
    el('dd', { 'data-wizard-summary-value': key }),
    ...((null === gotoStep) ? [] : [el('a', { id: `goto-${key}`, href: `#setup-step-${gotoStep}`, 'data-wizard-goto': String(gotoStep), 'data-wizard-return': '' })]),
]);
const indicator = (number) => el('li', { 'data-wizard-indicator-item': '' }, [
    el('a', { 'data-wizard-goto': String(number), 'data-wizard-indicator-link': '' }),
    el('span', { 'data-wizard-indicator-state': '' }),
]);

const form = el('form', { 'data-wizard': '', ...((null === firstStep) ? {} : { 'data-wizard-first-step': firstStep }) }, [
    el('ol', {}, [1, 2, 3].map(indicator)),
    step(1, {}, [
        el('fieldset', { 'data-wizard-required': 'Choose training or exam.' }, [
            ...serverError('mode-error'),
            groupError(),
            radio('mode', 'training', { 'data-long-length': 'false', 'data-skips-doubted': 'false' }, isFresh),
            radio('mode', 'exam', { 'data-long-length': 'true', 'data-skips-doubted': 'true' }, false),
        ]),
    ]),
    step(2, {}, [
        el('fieldset', { 'data-wizard-topics': '' }, [
            el('legend', {}, [el('span', { 'data-wizard-topic-count': '' })]),
            ...serverError('topics-error', 'topics-error'),
            topicBox('agentic_architecture', 'Agentic Architecture & Orchestration', isTopicTicked),
            topicBox('tool_design_mcp', 'Tool Design & MCP Integration', false),
            ...(isOtherExam ? [topicBox('dev_tools_mcp', 'Tools and MCP', false)] : []),
        ]),
    ]),
    step(3, {}, [
        ...serverError('setup-error'),
        el('fieldset', { 'data-wizard-required': LENGTH_ERROR, 'data-wizard-length': '', 'data-length-picked': String(isLengthPicked), 'data-default-length': '10', 'data-long-default-length': EXAM_LENGTH }, [
            ...(isLengthError ? [el('p', { id: 'length-error', 'data-wizard-server-error': '' })] : []),
            groupError(),
            ...LENGTH_PRESETS.map(lengthPreset),
        ]),
        el('input', { type: 'hidden', name: 'skip_doubted', value: '0' }),
        el('input', { type: 'checkbox', name: 'skip_doubted', value: '1', 'data-wizard-skip-doubted': '', ...checkedIf(isSkipDoubtedTicked) }),
        summaryRow('mode', 1),
        summaryRow('topics', 2),
        summaryRow('length', null),
        summaryRow('doubted', null),
        el('p', { 'data-wizard-setup-hint': '' }, [
            el('a', { href: '#setup-step-2', 'data-wizard-goto': '2', 'data-wizard-return': '' }),
        ]),
    ]),
    el('button', { type: 'button', id: 'back', 'data-wizard-back': '', hidden: '' }),
    el('button', { type: 'button', id: 'next', 'data-wizard-next': '', 'data-return-label': 'Back to summary', hidden: '' }, []),
    el('button', { type: 'submit', id: 'start', 'data-wizard-start': '' }),
]);
form.querySelector('[data-wizard-next]').textContent = 'Next';
const timedOffer = el('section', {}, [
    el('p', { id: 'timed-error', role: 'alert', tabindex: '-1', 'data-timed-error': '' }),
    el('form', { 'data-timed-start': '' }),
]);
const pageChildren = {
    none: [],
    'timed-error': [form, timedOffer],
};
const root = el('body', {}, pageChildren[page] ?? [form]);
const document = {
    querySelectorAll: (selector) => root.querySelectorAll(selector),
    querySelector: (selector) => root.querySelector(selector),
};

// The event goes from the target up through its parents, as a bubbling DOM event.
const dispatch = (target, type, extra = {}) => {
    const event = {
        type,
        target,
        defaultPrevented: false,
        preventDefault() {
            this.defaultPrevented = true;
        },
        ...extra,
    };
    let element = target;

    while (null !== element) {
        (element.listeners[type] ?? []).forEach((listener) => listener(event));
        element = element.parent;
    }

    return event;
};
const input = (name, value) => form.querySelector(`input[name="${name}"][value="${value}"]`);
const submit = () => {
    const event = dispatch(form, 'submit');

    if (false === event.defaultPrevented) {
        submitCount += 1;
    }
};

vm.runInNewContext(fs.readFileSync(scriptPath, 'utf8'), { document });

const actions = {
    next: () => dispatch(form.querySelector('[data-wizard-next]'), 'click'),
    back: () => dispatch(form.querySelector('[data-wizard-back]'), 'click'),
    goto: (number) => dispatch(form.querySelector(`[data-wizard-goto="${number}"][data-wizard-return]`), 'click'),
    change: (row) => dispatch(form.querySelector(`[data-wizard-summary-row="${row}"]`).querySelector('[data-wizard-goto]'), 'click'),
    hint: () => dispatch(form.querySelector('[data-wizard-setup-hint]').querySelector('[data-wizard-goto]'), 'click'),
    indicator: (number) => dispatch(form.querySelector(`[data-wizard-indicator-link][data-wizard-goto="${number}"]`), 'click'),
    check: (name, value) => {
        const target = input(name, value);
        form.querySelectorAll(`input[name="${name}"]`).filter((each) => ('radio' === each.attributes.type)).forEach((each) => {
            each.checked = false;
        });
        target.checked = true;
        dispatch(target, 'change');
    },
    uncheck: (name, value) => {
        const target = input(name, value);
        target.checked = false;
        dispatch(target, 'change');
    },
    enter: (name) => {
        const target = form.querySelector(`input[name="${name}"]`);
        const event = dispatch(target, 'keydown', { key: 'Enter' });

        if (false === event.defaultPrevented) {
            submit();
        }
    },
    submit,
};

(steps ?? '').split(',').filter((each) => ('' !== each)).forEach((each) => {
    const [action, ...rest] = each.split('-');
    actions[action](...rest);
});

const stepsShown = form.querySelectorAll('[data-wizard-step]');
const current = stepsShown.findIndex((each) => each.classList.contains('is-current-step'));
const indicators = form.querySelectorAll('[data-wizard-indicator-item]');
const summary = Object.fromEntries(form.querySelectorAll('[data-wizard-summary-row]').map((row) => [
    row.dataset.wizardSummaryRow,
    row.querySelector('[data-wizard-summary-value]').textContent,
]));

process.stdout.write(JSON.stringify({
    wizard: form.classList.contains('is-wizard'),
    noValidate: (true === form.noValidate),
    step: current + 1,
    current: indicators.findIndex((item) => ('step' === item.getAttribute('aria-current'))) + 1,
    done: indicators.filter((item) => item.classList.contains('is-done')).length,
    states: indicators.map((item) => item.querySelector('[data-wizard-indicator-state]').textContent),
    links: indicators.filter((item) => item.querySelector('[data-wizard-indicator-link]').hasAttribute('href')).length,
    focused: (null === focused) ? null : (focused.id ?? `${focused.attributes.name}-${focused.attributes.value}`),
    scrolled,
    firstStepAttribute: form.getAttribute('data-wizard-first-step'),
    buttons: ['back', 'next', 'start'].filter((id) => (false === form.querySelector(`[data-wizard-${id}]`).hidden)),
    nextLabel: form.querySelector('[data-wizard-next]').textContent,
    errors: form.querySelectorAll('[data-wizard-group-error]').filter((error) => (false === error.hidden)).map((error) => error.textContent),
    serverErrors: form.querySelectorAll('[data-wizard-server-error]').filter((error) => (false === error.hidden)).map((error) => error.id),
    invalid: form.querySelectorAll('input[aria-invalid="true"]').length,
    topicCount: form.querySelector('[data-wizard-topic-count]').textContent,
    summary,
    length: form.querySelector('input[name="length"]:checked')?.value ?? null,
    skipDoubted: form.querySelector('[data-wizard-skip-doubted]').checked,
    submitted: submitCount,
}));
