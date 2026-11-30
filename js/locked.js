// A setting locked while the grid is in service: disabled, a padlock beside it; a click opens it for this edit and says why once
document.querySelectorAll('[data-w4os-locked]').forEach((input) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-outline-secondary btn-sm ms-2 w4os-unlock';
    button.title = input.dataset.w4osUnlock || '';
    button.setAttribute('aria-label', button.title);
    button.innerHTML = '<i class="ti ti-lock" aria-hidden="true"></i>';
    const row = document.createElement('div');
    row.className = 'd-flex align-items-center w4os-locked';
    input.replaceWith(row);
    row.append(input, button);
    button.addEventListener('click', () => {
        input.disabled = false;
        input.focus();
        button.remove();
        const reason = document.createElement('small');
        reason.className = 'form-hint w4os-locked-reason';
        reason.textContent = input.dataset.w4osLocked;
        row.after(reason);
    });
});
