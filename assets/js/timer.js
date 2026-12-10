// Timed exam countdown. It only shows the time left; the server keeps the deadline. At zero, or when a hidden page
// shows again after zero, it submits the page's finish form with the button marked data-timer-finish: the hidden
// "Save and finish exam" button of a question, or the finish button of the step before the finish.
// Clocks: performance.now() counts the awake time and ignores steps of the system clock (NTP), but it stops during a
// system sleep. So the wall clock (Date.now) adds only the time that passed while the page was hidden (or frozen
// until pageshow): when it shows again, the part of the wall-clock gap that the awake clock did not see.
(() => {
    const SECOND_MS = 1000;
    const SECONDS_PER_MINUTE = 60;
    const LOW_SECONDS = 300;

    const format = (seconds) => {
        const minutes = Math.floor(seconds / SECONDS_PER_MINUTE);
        const rest = String(seconds % SECONDS_PER_MINUTE).padStart(2, '0');

        return `${minutes}:${rest}`;
    };

    const start = (timer) => {
        const value = timer.querySelector('.exam-timer-value');
        const finishButton = document.querySelector('button[data-timer-finish]');
        const secondsLeft = Number.parseInt(timer.dataset.secondsLeft, 10);
        const startedAt = performance.now();
        let sleptMs = 0;
        let lastWallMs = Date.now();
        let lastAwakeMs = startedAt;
        let hasPosted = false;
        let intervalId = null;

        const postFinish = () => {
            const canPost = (false === hasPosted) && (null !== finishButton);

            if (canPost) {
                hasPosted = true;
                finishButton.form.requestSubmit(finishButton);
            }
        };

        // Moves the comparison point to now. A wall-clock step between two ticks of a visible page counts as a step, not
        // a sleep; a step in the last second before the page hides can still count as sleep, and the server deadline
        // decides.
        const markClocks = () => {
            lastWallMs = Date.now();
            lastAwakeMs = performance.now();
        };

        const addSleep = () => {
            const wallGapMs = Date.now() - lastWallMs;
            const awakeGapMs = performance.now() - lastAwakeMs;
            sleptMs += Math.max(0, wallGapMs - awakeGapMs);
            markClocks();
        };

        const show = () => {
            const elapsedMs = (performance.now() - startedAt) + sleptMs;
            const remainingMs = Math.max(0, (secondsLeft * SECOND_MS) - elapsedMs);
            const seconds = Math.ceil(remainingMs / SECOND_MS);
            value.textContent = format(seconds);
            timer.classList.toggle('is-low', (LOW_SECONDS >= seconds));

            if (0 === seconds) {
                window.clearInterval(intervalId);
                postFinish();
            }
        };

        const tick = () => {
            if (false === document.hidden) {
                markClocks();
            }

            show();
        };

        const wake = () => {
            addSleep();
            show();
        };

        if (Number.isFinite(secondsLeft)) {
            intervalId = window.setInterval(tick, SECOND_MS);
            // A hidden or sleeping tab gets few timer wake-ups; check at once when the page shows again.
            document.addEventListener('visibilitychange', wake);
            window.addEventListener('pageshow', wake);
            show();
        }
    };

    const timer = document.querySelector('[data-seconds-left]');

    if (null !== timer) {
        start(timer);
    }
})();
