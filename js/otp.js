(() => {
    const inputs = Array.from(document.querySelectorAll('[data-otp-digit]'));
    if (!inputs.length) return;

    const placeDigits = (startIndex, rawDigits) => {
        const chars = rawDigits.replace(/\D/g, '').split('');
        if (!chars.length) return;

        let pos = startIndex;
        chars.forEach((char) => {
            if (pos >= inputs.length) return;
            inputs[pos].value = char;
            pos += 1;
        });

        const target = Math.min(pos, inputs.length - 1);
        inputs[target].focus();
        if (pos < inputs.length) {
            inputs[target].select();
        }
    };

    inputs.forEach((input, index) => {
        input.addEventListener('keydown', (event) => {
            if (event.ctrlKey || event.metaKey || event.altKey) return;

            if (event.key.length === 1 && !/[0-9]/.test(event.key)) {
                event.preventDefault();
                return;
            }

            if (event.key === 'Backspace' && input.value === '' && index > 0) {
                inputs[index - 1].value = '';
                inputs[index - 1].focus();
                event.preventDefault();
            } else if (event.key === 'ArrowLeft' && index > 0) {
                inputs[index - 1].focus();
                event.preventDefault();
            } else if (event.key === 'ArrowRight' && index < inputs.length - 1) {
                inputs[index + 1].focus();
                event.preventDefault();
            }
        });

        input.addEventListener('beforeinput', (event) => {
            if (event.data && /\D/.test(event.data)) {
                event.preventDefault();
            }
        });

        input.addEventListener('input', () => {
            const digits = input.value.replace(/\D/g, '');
            if (!digits) {
                input.value = '';
                return;
            }
            placeDigits(index, digits);
        });

        input.addEventListener('paste', (event) => {
            const text = (event.clipboardData || window.clipboardData).getData('text') || '';
            const digits = text.replace(/\D/g, '');
            event.preventDefault();
            if (digits) {
                placeDigits(index, digits);
            }
        });

        input.addEventListener('focus', () => {
            input.select();
        });
    });

    inputs[0].focus();
})();
