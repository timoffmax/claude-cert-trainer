// Quiz setup wizard (form[data-wizard]): shows one step of the setup form at a time, with Back and Next, a step
// indicator and a summary. Without this script the whole form shows and posts as one page. It is still one form and
// one POST: the server checks every value and names the step to open (data-wizard-first-step: the first step with an
// error, else the summary of the user's last setup or of a domain link, else step 1). is-wizard comes last, so a script that fails before
// it leaves the whole form usable. A timed exam that cannot start comes back with its own error below the wizard
// (data-timed-error): after the wizard opens, the focus goes there.
(() => {
    const FORM_SELECTOR = 'form[data-wizard]';
    const STEP_SELECTOR = '[data-wizard-step]';
    const HEADING_SELECTOR = '[data-wizard-heading]';
    const INDICATOR_SELECTOR = '[data-wizard-indicator-item]';
    const INDICATOR_LINK_SELECTOR = '[data-wizard-indicator-link]';
    const INDICATOR_STATE_SELECTOR = '[data-wizard-indicator-state]';
    const BACK_SELECTOR = '[data-wizard-back]';
    const NEXT_SELECTOR = '[data-wizard-next]';
    const START_SELECTOR = '[data-wizard-start]';
    const REQUIRED_SELECTOR = '[data-wizard-required]';
    const GROUP_ERROR_SELECTOR = '[data-wizard-group-error]';
    const SERVER_ERROR_SELECTOR = '[data-wizard-server-error]';
    const TOPICS_SELECTOR = '[data-wizard-topics]';
    const TOPIC_COUNT_SELECTOR = '[data-wizard-topic-count]';
    const GOTO_SELECTOR = '[data-wizard-goto]';
    const LENGTH_SELECTOR = '[data-wizard-length]';
    const LENGTH_RADIO_SELECTOR = 'input[name="length"]';
    const SKIP_DOUBTED_SELECTOR = '[data-wizard-skip-doubted]';
    const SUMMARY_ROW_SELECTOR = '[data-wizard-summary-row]';
    const SUMMARY_VALUE_SELECTOR = '[data-wizard-summary-value]';
    const TIMED_ERROR_SELECTOR = '[data-timed-error]';
    const INPUT_SELECTOR = 'input';
    const CHECKED_SELECTOR = 'input:checked';
    const MODE_CHECKED_SELECTOR = 'input[name="mode"]:checked';
    const LENGTH_CHECKED_SELECTOR = 'input[name="length"]:checked';
    const TOPIC_CHECKED_SELECTOR = 'input[name="topics[]"]:checked';
    const TOPIC_NAME = 'topics[]';
    const LENGTH_NAME = 'length';
    const SKIP_DOUBTED_NAME = 'skip_doubted';
    const WIZARD_CLASS = 'is-wizard';
    const CURRENT_CLASS = 'is-current-step';
    const DONE_CLASS = 'is-done';
    const ARIA_CURRENT = 'aria-current';
    const ARIA_CURRENT_STEP = 'step';
    const ARIA_INVALID = 'aria-invalid';
    const HREF = 'href';
    const RETURN_ATTRIBUTE = 'data-wizard-return';
    const KEY_FIRST_STEP = 'wizardFirstStep';
    const KEY_LONG_LENGTH = 'longLength';
    const KEY_LENGTH_PICKED = 'lengthPicked';
    const KEY_SKIPS_DOUBTED = 'skipsDoubted';
    const SCROLL_OPTIONS = { block: 'center' };
    const ENTER = 'Enter';
    const INPUT_TAG = 'INPUT';
    const TRUE = 'true';
    const ROW_MODE = 'mode';
    const ROW_TOPICS = 'topics';
    const ROW_LENGTH = 'length';
    const ROW_DOUBTED = 'doubted';
    const DOUBTED_SKIPPED = 'Skipped';
    const DOUBTED_ASKED = 'Asked';
    const NOT_CHOSEN = 'Not chosen';
    const DONE_TEXT = '(done)';
    const ALL_TOPICS = 'All, by the exam weights';
    const NO_TOPIC_COUNT = '(optional, all)';
    const TOPIC_JOINER = ', ';
    const defaultLengthText = (length) => `${length} (the default)`;
    const topicCountText = (count) => ((0 === count) ? NO_TOPIC_COUNT : `(${count} ticked)`);
    const topicsText = (boxes) => {
        const labels = boxes.map((box) => box.dataset.label);

        return ((0 === boxes.length) ? ALL_TOPICS : labels.join(TOPIC_JOINER));
    };

    const wire = (form) => {
        const steps = [...form.querySelectorAll(STEP_SELECTOR)];
        const indicators = [...form.querySelectorAll(INDICATOR_SELECTOR)];
        const back = form.querySelector(BACK_SELECTOR);
        const next = form.querySelector(NEXT_SELECTOR);
        const start = form.querySelector(START_SELECTOR);
        const topics = form.querySelector(TOPICS_SELECTOR);
        const topicCount = form.querySelector(TOPIC_COUNT_SELECTOR);
        const lengthGroup = form.querySelector(LENGTH_SELECTOR);
        const lengthRadios = [...lengthGroup.querySelectorAll(LENGTH_RADIO_SELECTOR)];
        const skipDoubted = form.querySelector(SKIP_DOUBTED_SELECTOR);
        const nextLabel = next.textContent;
        const lastIndex = steps.length - 1;
        let current = 0;
        // After a summary "Change" link: Next reads "Back to summary" and returns there.
        let isReturning = false;
        // Until the user picks a length (or the server renders one as picked), the preset follows the setup's default.
        let isLengthPicked = (TRUE === lengthGroup.dataset[KEY_LENGTH_PICKED]);

        const checked = (selector) => form.querySelector(selector);
        const isTrue = (input, key) => ((null !== input) && (TRUE === input.dataset[key]));
        // The modes of an exam skip the questions the answer check doubts by default.
        const skipsDoubtedByDefault = () => {
            const mode = checked(MODE_CHECKED_SELECTOR);

            return isTrue(mode, KEY_SKIPS_DOUBTED);
        };
        // Until the user changes the box (or the server renders another state than the mode's default), it follows
        // the mode.
        let isSkipDoubtedPicked = (skipDoubted.checked !== skipsDoubtedByDefault());
        const labelOf = (input) => ((null === input) ? NOT_CHOSEN : input.dataset.label);
        const tickedTopics = () => [...form.querySelectorAll(TOPIC_CHECKED_SELECTOR)];
        const shownServerErrors = (element) => {
            const errors = [...element.querySelectorAll(SERVER_ERROR_SELECTOR)];

            return errors.filter((error) => (false === error.hidden));
        };
        const hasServerError = (element) => {
            const errors = shownServerErrors(element);

            return (0 < errors.length);
        };

        // The count of the ticked domains shows next to the list's title.
        const syncTopics = () => {
            const ticked = tickedTopics();
            topicCount.textContent = topicCountText(ticked.length);
        };

        const defaultLength = () => {
            const mode = checked(MODE_CHECKED_SELECTOR);
            const isLong = isTrue(mode, KEY_LONG_LENGTH);

            return (isLong ? lengthGroup.dataset.longDefaultLength : lengthGroup.dataset.defaultLength);
        };

        // The chosen preset as a number, or null when none is chosen.
        const wantedLength = () => {
            const radio = checked(LENGTH_CHECKED_SELECTOR);

            return ((null === radio) ? null : Number(radio.value));
        };

        // A length the user has not picked moves to the default of the current mode.
        const syncDefaultLength = () => {
            const wanted = defaultLength();

            if (false === isLengthPicked) {
                lengthRadios.forEach((radio) => {
                    radio.checked = (wanted === radio.value);
                });
            }
        };

        // A "skip doubted questions" box the user has not changed moves to the default of the current mode.
        const syncDefaultSkipDoubted = () => {
            if (false === isSkipDoubtedPicked) {
                skipDoubted.checked = skipsDoubtedByDefault();
            }
        };

        const summaryValues = () => {
            const mode = checked(MODE_CHECKED_SELECTOR);
            const pickedTopics = tickedTopics();
            const wanted = wantedLength();
            const pickedText = (isLengthPicked ? String(wanted) : defaultLengthText(wanted));

            return {
                [ROW_MODE]: labelOf(mode),
                [ROW_TOPICS]: topicsText(pickedTopics),
                [ROW_LENGTH]: ((null === wanted) ? NOT_CHOSEN : pickedText),
                [ROW_DOUBTED]: (skipDoubted.checked ? DOUBTED_SKIPPED : DOUBTED_ASKED),
            };
        };

        const syncSummary = () => {
            const values = summaryValues();
            const rows = [...form.querySelectorAll(SUMMARY_ROW_SELECTOR)];
            rows.forEach((row) => {
                const cell = row.querySelector(SUMMARY_VALUE_SELECTOR);
                cell.textContent = values[row.dataset.wizardSummaryRow];
            });
        };

        // A done step links back to itself.
        const syncIndicators = () => {
            indicators.forEach((item, position) => {
                const isCurrent = (position === current);
                const isDone = (position < current);
                const link = item.querySelector(INDICATOR_LINK_SELECTOR);
                const state = item.querySelector(INDICATOR_STATE_SELECTOR);
                item.classList.toggle(DONE_CLASS, isDone);
                state.textContent = (isDone ? DONE_TEXT : '');

                if (isCurrent) {
                    item.setAttribute(ARIA_CURRENT, ARIA_CURRENT_STEP);
                }

                if (false === isCurrent) {
                    item.removeAttribute(ARIA_CURRENT);
                }

                if (isDone) {
                    link.setAttribute(HREF, `#${steps[position].id}`);
                }

                if (false === isDone) {
                    link.removeAttribute(HREF);
                }
            });
        };

        const hideServerErrors = (group) => {
            const errors = shownServerErrors(group);
            errors.forEach((error) => {
                error.hidden = true;
            });
        };

        // The script's error of a group; it replaces the server's error of the same group, so no message shows twice.
        const showGroupError = (group, { isShown }) => {
            const error = group.querySelector(GROUP_ERROR_SELECTOR);
            const inputs = [...group.querySelectorAll(INPUT_SELECTOR)];
            error.textContent = (isShown ? group.dataset.wizardRequired : '');
            error.hidden = (false === isShown);
            inputs.forEach((input) => {
                if (isShown) {
                    input.setAttribute(ARIA_INVALID, TRUE);
                }

                if (false === isShown) {
                    input.removeAttribute(ARIA_INVALID);
                }
            });

            if (isShown) {
                hideServerErrors(group);
            }
        };

        // A group that must have a choice and has none.
        const isInvalid = (group) => {
            const choices = group.querySelectorAll(CHECKED_SELECTOR);

            return (0 === choices.length);
        };

        const requiredGroups = (step) => [...step.querySelectorAll(REQUIRED_SELECTOR)];

        // Shows an error in every invalid group of the step and returns the first of them, or null.
        const firstInvalid = (step) => {
            const groups = requiredGroups(step);
            const invalid = groups.filter(isInvalid);
            groups.forEach((group) => {
                const isShown = invalid.includes(group);
                showGroupError(group, { isShown });
            });

            return invalid[0] ?? null;
        };

        const hasInvalid = (step) => {
            const groups = requiredGroups(step);

            return groups.some(isInvalid);
        };

        const focusGroup = (group) => {
            const input = group.querySelector(INPUT_SELECTOR);
            input.focus();
        };

        const show = (index, { moveFocus }) => {
            const step = steps[index];
            const heading = step.querySelector(HEADING_SELECTOR);
            current = index;
            isReturning = isReturning && (lastIndex !== index);
            steps.forEach((each, position) => each.classList.toggle(CURRENT_CLASS, (position === index)));
            syncIndicators();
            back.hidden = (0 === index);
            next.hidden = (lastIndex === index);
            next.textContent = (isReturning ? next.dataset.returnLabel : nextLabel);
            start.hidden = (lastIndex !== index);
            syncSummary();

            if (moveFocus) {
                heading.focus();
            }
        };

        // Back to the summary, unless a later step lacks a choice.
        const returnTarget = () => {
            const index = steps.findIndex((step, position) => ((position > current) && hasInvalid(step)));

            return ((-1 === index) ? lastIndex : index);
        };

        // Next checks only the current step; the server checks the whole setup at Start.
        const goNext = () => {
            const step = steps[current];
            const invalid = firstInvalid(step);

            if (null !== invalid) {
                focusGroup(invalid);
            }

            if ((null === invalid) && (lastIndex > current)) {
                const target = (isReturning ? returnTarget() : (current + 1));
                show(target, { moveFocus: true });
            }
        };

        const goBack = () => {
            isReturning = false;

            if (0 < current) {
                show((current - 1), { moveFocus: true });
            }
        };

        // Start checks every step: the first one with an invalid group opens with its error, with no POST.
        const startOrShowInvalid = (event) => {
            const invalid = steps.map(firstInvalid);
            const index = invalid.findIndex((group) => (null !== group));

            if (-1 !== index) {
                event.preventDefault();
                show(index, { moveFocus: false });
                focusGroup(invalid[index]);
            }
        };

        // A submit before the last step (Enter in a field the keydown did not see) goes to the next step instead.
        const onSubmit = (event) => {
            const isLast = (lastIndex === current);

            if (false === isLast) {
                event.preventDefault();
                goNext();
            }

            if (isLast) {
                startOrShowInvalid(event);
            }
        };

        // Enter in a field goes to the next step; only on the last step does it start the quiz.
        const onKeyDown = (event) => {
            const isField = (INPUT_TAG === event.target.tagName);

            if ((ENTER === event.key) && isField && (lastIndex !== current)) {
                event.preventDefault();
                goNext();
            }
        };

        // A group that is valid now loses its errors, the script's and the server's.
        const clearIfValid = (group) => {
            if ((null !== group) && (false === isInvalid(group))) {
                showGroupError(group, { isShown: false });
                hideServerErrors(group);
            }
        };

        const refresh = () => {
            syncTopics();
            syncDefaultLength();
            syncDefaultSkipDoubted();
            syncIndicators();
            syncSummary();
        };

        // A summary or hint link (data-wizard-return) opens its step in "Back to summary" mode; an indicator link of a
        // done step (it has an href only then) opens it as Back does.
        const goTo = (link) => {
            const number = Number(link.dataset.wizardGoto);

            if (link.hasAttribute(HREF)) {
                isReturning = link.hasAttribute(RETURN_ATTRIBUTE);
                show((number - 1), { moveFocus: true });
            }
        };

        const onClick = (event) => {
            const link = event.target.closest(GOTO_SELECTOR);

            if (null !== link) {
                event.preventDefault();
                goTo(link);
            }
        };

        // A new choice clears the errors of its group and updates the domain count, the default length, the indicator
        // and the summary. A length choice stays picked, and so does a change of the "skip doubted questions" box. A
        // new domain choice clears the server's error of the domains.
        const onChange = (event) => {
            const group = event.target.closest(REQUIRED_SELECTOR);
            isLengthPicked = isLengthPicked || (LENGTH_NAME === event.target.name);
            isSkipDoubtedPicked = isSkipDoubtedPicked || (SKIP_DOUBTED_NAME === event.target.name);
            clearIfValid(group);

            if (TOPIC_NAME === event.target.name) {
                hideServerErrors(topics);
            }

            refresh();
        };

        // The step the server named (step 1 when it names none); after a 422 answer the focus goes to its first error,
        // so a screen reader reads why the page came back.
        const openAtStart = () => {
            const number = Number(form.dataset[KEY_FIRST_STEP]);
            const isKnown = Number.isInteger(number) && (0 < number) && (steps.length >= number);
            const index = (isKnown ? (number - 1) : 0);
            const errors = shownServerErrors(steps[index]);
            show(index, { moveFocus: false });

            if (0 < errors.length) {
                errors[0].focus();
            }
        };

        // The wizard checks each step itself and shows the server's messages, so the browser's own bubbles stay off.
        form.noValidate = true;
        syncTopics();
        syncDefaultLength();
        openAtStart();
        back.addEventListener('click', goBack);
        next.addEventListener('click', goNext);
        form.addEventListener('click', onClick);
        form.addEventListener('change', onChange);
        form.addEventListener('keydown', onKeyDown);
        form.addEventListener('submit', onSubmit);
        form.classList.add(WIZARD_CLASS);
    };

    // The timed exam's error, so a screen reader reads why the page came back; without this script it still shows.
    const focusTimedError = () => {
        const error = document.querySelector(TIMED_ERROR_SELECTOR);

        if (null !== error) {
            error.focus();
            error.scrollIntoView(SCROLL_OPTIONS);
        }
    };

    const forms = document.querySelectorAll(FORM_SELECTOR);
    forms.forEach(wire);
    focusTimedError();
})();
