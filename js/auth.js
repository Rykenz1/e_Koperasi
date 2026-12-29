document.querySelectorAll('.password-toggle').forEach((btn) => {
    const field = btn.closest('.password-field');
    const input = field ? field.querySelector('input') : null;
    if (!input) return;

    btn.addEventListener('click', () => {
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.classList.toggle('is-visible', show);
        btn.setAttribute('aria-pressed', String(show));
        btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        btn.setAttribute('title', show ? 'Hide password' : 'Show password');
    });
});
