/* ==========================================================================
   e-Koperasi - Customers (Admin)
   Prefills the Suspend/Ban modal from the clicked row's data attributes.
   ========================================================================== */

(function () {
    var modal = document.getElementById('customerStatusModal');
    if (!modal) {
        return;
    }

    var actionInput = document.getElementById('customerStatusAction');
    var userIdInput = document.getElementById('customerStatusUserId');
    var nameEl = document.getElementById('customerStatusName');
    var titleEl = document.getElementById('customerStatusTitle');
    var hintEl = document.getElementById('customerStatusHint');
    var reasonInput = document.getElementById('customerStatusReason');
    var submitBtn = document.getElementById('customerStatusSubmit');

    document.querySelectorAll('.js-customer-status').forEach(function (button) {
        button.addEventListener('click', function () {
            var action = button.getAttribute('data-action') === 'ban' ? 'ban' : 'suspend';
            var isBan = action === 'ban';
            var username = button.getAttribute('data-username') || '';

            actionInput.value = action;
            userIdInput.value = button.getAttribute('data-user-id') || '';
            nameEl.textContent = username;
            titleEl.textContent = isBan ? 'Ban Customer' : 'Suspend Customer';
            submitBtn.textContent = isBan ? 'Ban Customer' : 'Suspend Customer';
            submitBtn.classList.toggle('cust-btn-danger', isBan);
            hintEl.textContent = isBan
                ? 'The customer will be signed out immediately and blocked from logging in. This reason is shown on their login page.'
                : 'The customer will be signed out immediately and blocked from logging in until reactivated. This reason is shown on their login page.';

            reasonInput.value = '';
            reasonInput.required = true;
            reasonInput.focus();
            openModal('customerStatusModal');
        });
    });
})();
