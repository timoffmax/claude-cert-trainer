// Runs assets/js/timer.js against a fake page and two fake clocks, then prints what the page shows as JSON.
// Usage: node timer-harness.js SCRIPT SECONDS_LEFT WALL_STEP_MS MONOTONIC_STEP_MS EVENT HIDDEN
// After the load it moves the wall clock and the monotonic clock by their steps (a system sleep moves only the wall
// clock, a clock step too), with the page hidden during the steps when HIDDEN is 1. Then it fires EVENT: tick (the
// interval), visibilitychange (the page shows again) or pageshow.
'use strict';

const fs = require('fs');
const vm = require('vm');

const [scriptPath, secondsLeft, wallStep, monotonicStep, eventName, hidden] = process.argv.slice(2);
const listeners = { document: {}, window: {} };
const clocks = { wall: 1800000000000, monotonic: 5000 };
const value = { textContent: '' };
const intervals = [];
let submitCount = 0;

const listen = (target) => (type, listener) => {
    target[type] = [...(target[type] ?? []), listener];
};
const finishButton = { form: { requestSubmit: () => { submitCount += 1; } } };
const timer = {
    dataset: { secondsLeft },
    querySelector: () => value,
    classList: { toggle: () => undefined },
};
// The page has only what the templates give: the timer and one button marked data-timer-finish.
const elements = { '[data-seconds-left]': timer, 'button[data-timer-finish]': finishButton };
const document = {
    hidden: false,
    querySelector: (selector) => (elements[selector] ?? null),
    addEventListener: listen(listeners.document),
};
const window = {
    setInterval: (callback) => {
        intervals.push(callback);

        return intervals.length;
    },
    clearInterval: () => undefined,
    addEventListener: listen(listeners.window),
};
const context = {
    document,
    window,
    performance: { now: () => clocks.monotonic },
    Date: { now: () => clocks.wall },
    Math,
    Number,
    String,
};

vm.runInNewContext(fs.readFileSync(scriptPath, 'utf8'), context);
document.hidden = ('1' === hidden);
clocks.wall += Number(wallStep);
clocks.monotonic += Number(monotonicStep);
const handlers = {
    tick: intervals,
    visibilitychange: listeners.document.visibilitychange ?? [],
    pageshow: listeners.window.pageshow ?? [],
};
document.hidden = ('tick' === eventName) && document.hidden;
handlers[eventName].forEach((listener) => listener());
process.stdout.write(JSON.stringify({ shown: value.textContent, submitCount }));
