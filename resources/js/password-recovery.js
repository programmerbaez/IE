const validCharacter = /^[A-HJ-NP-Z2-9]$/;
const normalize = (value) => value.replace(/[\s-]/g, '').toUpperCase();

export function initPasswordRecovery(section) {
    const form = section.querySelector('[data-code-form]');
    const digits = [...form.querySelectorAll('[data-code-digit]')];
    const button = form.querySelector('[data-code-submit]');
    const status = form.querySelector('[data-code-status]');
    const countdown = section.querySelector('[data-code-countdown]');
    const expiresAt = Date.parse(section.dataset.expiresAt);
    let submitting = false;
    let expired = false;

    const complete = () => digits.every((input) => validCharacter.test(input.value));
    const focusDigit = (index) => {
        digits[index]?.focus();
        digits[index]?.select();
    };

    function updateCountdown() {
        const remaining = Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000));
        expired = remaining === 0;
        countdown.textContent = expired
            ? 'El código venció. Solicita uno nuevo.'
            : `El código vence en ${Math.floor(remaining / 60)}:${String(remaining % 60).padStart(2, '0')}.`;
        button.disabled = submitting || expired;
        if (expired && !submitting) status.textContent = countdown.textContent;
    }

    function submitIfComplete() {
        updateCountdown();
        if (submitting || expired || !complete()) return;
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(button);
        } else {
            button.click();
        }
    }

    function fillCode(value, index) {
        if (submitting || expired || !value || ![...value].every((character) => validCharacter.test(character))) return;
        const start = value.length === digits.length ? 0 : index;
        if (start + value.length > digits.length) return;
        if (value.length === digits.length) digits.forEach((input) => { input.value = ''; });
        [...value].forEach((character, offset) => { digits[start + offset].value = character; });
        focusDigit(Math.min(start + value.length, digits.length - 1));
        submitIfComplete();
    }

    digits.forEach((input, index) => {
        // Allow the browser to deliver an entire autofilled code in one input event.
        input.maxLength = digits.length;
        input.addEventListener('focus', () => input.select());
        input.addEventListener('paste', (event) => {
            event.preventDefault();
            fillCode(normalize(event.clipboardData?.getData('text') || ''), index);
        });
        input.addEventListener('input', (event) => {
            if (event.isComposing || submitting) return;
            const value = normalize(input.value);
            input.value = '';
            fillCode(value, index);
        });
        input.addEventListener('keydown', (event) => {
            if (submitting || event.isComposing || event.ctrlKey || event.metaKey || event.altKey) return;
            if (event.key === 'Backspace' && !input.value && index > 0) {
                event.preventDefault();
                digits[index - 1].value = '';
                focusDigit(index - 1);
            } else if (event.key === 'ArrowLeft' && index > 0) {
                event.preventDefault();
                focusDigit(index - 1);
            } else if (event.key === 'ArrowRight' && index < digits.length - 1) {
                event.preventDefault();
                focusDigit(index + 1);
            }
        });
    });

    form.addEventListener('submit', (event) => {
        updateCountdown();
        if (submitting || expired || !complete()) {
            event.preventDefault();
            return;
        }
        submitting = true;
        digits.forEach((input) => { input.readOnly = true; });
        button.disabled = true;
        button.textContent = 'Verificando código…';
        status.textContent = 'Verificando código…';
        form.setAttribute('aria-busy', 'true');
    });

    updateCountdown();
    const timer = window.setInterval(() => {
        updateCountdown();
        if (expired) window.clearInterval(timer);
    }, 1000);

    // Restore an editable form if the browser returns it from its back/forward cache.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        submitting = false;
        digits.forEach((input) => { input.readOnly = false; input.value = ''; });
        form.removeAttribute('aria-busy');
        button.textContent = 'Verificar código';
        status.textContent = '';
        updateCountdown();
        if (!expired) focusDigit(0);
    });
}
