/* ==========================================================================
   e-Koperasi - Outlet Dashboard
   Page-specific logic for outlet_dashboard.php only.
   Functions stay global because the PHP renders inline onclick handlers
   that pass database rows in as arguments.
   ========================================================================== */

// CSRF token for the forms this file builds dynamically (the 4s order queue).
const CSRF_TOKEN = document.querySelector('meta[name="csrf-token"]')?.content || '';

// Switch the Add-Item modal between "New Product" and "From Catalog"
function switchAddMode(mode) {
    const newForm = document.getElementById('newProductForm');
    const exForm = document.getElementById('existingProductForm');
    const tabNew = document.getElementById('tabNewBtn');
    const tabEx = document.getElementById('tabExistingBtn');

    // Do not leave a catalog picker open when the tab is hidden and reopened.
    if (exForm) {
        exForm.querySelectorAll('.combobox-panel').forEach(panel => { panel.hidden = true; });
        exForm.querySelectorAll('.combobox-input').forEach(input => {
            input.setAttribute('aria-expanded', 'false');
        });
    }

    if (mode === 'existing' && exForm) {
        newForm.style.display = 'none';
        exForm.style.display = 'block';
        tabNew.classList.remove('active');
        tabEx.classList.add('active');
    } else {
        newForm.style.display = 'block';
        if (exForm) exForm.style.display = 'none';
        tabNew.classList.add('active');
        if (tabEx) tabEx.classList.remove('active');
    }
}

// ---------------------------------------------------------------------------
// "From Catalog" bulk rows: each row has its own searchable combobox over the
// master products this outlet does not carry yet. Products already chosen in
// another row are hidden from the picker and rejected again on the server.
// ---------------------------------------------------------------------------
(function initCatalogBulkForm() {
    const form = document.getElementById('existingProductForm');
    const rowsBox = document.getElementById('catalogBulkRows');
    const template = document.getElementById('catalogRowTemplate');
    const addRowBtn = document.getElementById('addCatalogRowBtn');
    const errorBox = document.getElementById('catalogBulkError');
    if (!form || !rowsBox || !template || !addRowBtn) return;

    const products = Array.isArray(window.CATALOG_PRODUCTS) ? window.CATALOG_PRODUCTS : [];
    const MAX_OPTIONS = 50;
    const DEFAULT_STOCK = '10';
    const DEFAULT_REORDER = '5';
    const DEFAULT_STATUS = 'Active';
    let rowSequence = 0;

    function showError(message) {
        if (!errorBox) return;
        errorBox.textContent = message;
        errorBox.hidden = false;
    }

    function hideError() {
        if (!errorBox || errorBox.hidden) return;
        errorBox.textContent = '';
        errorBox.hidden = true;
    }

    function allRows() {
        return Array.from(rowsBox.querySelectorAll('.catalog-bulk-row'));
    }

    function selectedIds(exceptRow) {
        const ids = new Set();
        allRows().forEach(row => {
            if (row === exceptRow) return;
            const value = row.querySelector('.catalog-product-value').value.trim();
            if (value) ids.add(parseInt(value, 10));
        });
        return ids;
    }

    function rowHasContent(row) {
        const product = row.querySelector('.catalog-product-value').value.trim();
        const stock = row.querySelector('input[name="stock_quantity[]"]').value.trim();
        const reorder = row.querySelector('input[name="reorder_level[]"]').value.trim();
        const status = row.querySelector('select[name="status[]"]').value;
        // Mirrors the server: a row with only the default values is untouched.
        return !!(product || stock !== DEFAULT_STOCK || reorder !== DEFAULT_REORDER || status !== DEFAULT_STATUS);
    }

    function updateDeleteButtons() {
        const rows = allRows();
        rows.forEach((row, index) => {
            const button = row.querySelector('.bulk-delete');
            // Keep the 32px slot so every row's fields line up, even though
            // the first row cannot be removed.
            const unavailable = rows.length <= 1 || index === 0;
            button.style.visibility = unavailable ? 'hidden' : 'visible';
            button.disabled = unavailable;
        });
    }

    function createRow() {
        const row = template.content.firstElementChild.cloneNode(true);
        rowSequence++;
        rowsBox.appendChild(row);

        const picker = row.querySelector('.catalog-combobox');
        const input = picker.querySelector('.combobox-input');
        const hidden = picker.querySelector('.catalog-product-value');
        const panel = picker.querySelector('.combobox-panel');
        const optionsBox = picker.querySelector('.combobox-options');
        const hint = row.querySelector('.catalog-row-hint');
        const defaultHint = hint ? hint.textContent.trim() : '';
        const panelId = 'catalogProductPanel-' + rowSequence;
        panel.id = panelId;
        input.setAttribute('aria-controls', panelId);
        optionsBox.id = panelId + '-options';

        let activeIndex = -1;
        let optionRows = [];

        function matches(item, query) {
            const terms = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
            if (!terms.length) return true;
            const haystack = (item.name + ' ' + item.group + ' ' + item.category).toLowerCase();
            return terms.every(term => haystack.indexOf(term) !== -1);
        }

        function setActive(index, scroll) {
            optionRows.forEach(option => option.button.classList.remove('is-active'));
            activeIndex = index;
            const option = optionRows[activeIndex];
            if (!option) return;
            option.button.classList.add('is-active');
            if (scroll) option.button.scrollIntoView({ block: 'nearest' });
        }

        function closePanel() {
            panel.hidden = true;
            panel.classList.remove('drop-up');
            input.setAttribute('aria-expanded', 'false');
            activeIndex = -1;
        }

        function positionPanel() {
            panel.classList.remove('drop-up');
            // The form is the modal's scroll container; flip the menu above
            // the input when it would otherwise be clipped at the bottom.
            const bounds = form.getBoundingClientRect();
            const rect = panel.getBoundingClientRect();
            const roomAbove = rect.top - bounds.top;
            panel.classList.toggle('drop-up', rect.bottom > bounds.bottom && roomAbove > rect.height);
        }

        function selectItem(item) {
            input.value = item.name;
            hidden.value = String(item.id);
            if (hint) {
                hint.textContent = 'Selected \u00b7 RM ' + item.price +
                    (item.group ? ' \u00b7 ' + item.group : '') +
                    (item.category ? ' \u00b7 ' + item.category : '');
            }
            closePanel();
            hideError();
        }

        function renderOptions(query) {
            optionsBox.textContent = '';
            optionRows = [];
            activeIndex = -1;

            const used = selectedIds(row);
            const available = products.filter(item => !used.has(parseInt(item.id, 10)));
            const found = available.filter(item => matches(item, query));

            if (!found.length) {
                const empty = document.createElement('div');
                empty.className = 'combobox-empty';
                empty.textContent = available.length
                    ? 'No catalog item matches this search.'
                    : 'All catalog products are already selected.';
                optionsBox.appendChild(empty);
                return;
            }

            found.slice(0, MAX_OPTIONS).forEach(item => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'combobox-option catalog-option';
                button.setAttribute('role', 'option');

                const main = document.createElement('span');
                main.className = 'catalog-option-main';
                const name = document.createElement('span');
                name.className = 'catalog-option-name';
                name.textContent = item.name;
                const price = document.createElement('span');
                price.className = 'catalog-option-price';
                price.textContent = 'RM ' + item.price;
                main.appendChild(name);
                main.appendChild(price);
                button.appendChild(main);

                const metaText = [item.group, item.category].filter(Boolean).join(' \u00b7 ');
                if (metaText) {
                    const meta = document.createElement('span');
                    meta.className = 'catalog-option-meta';
                    meta.textContent = metaText;
                    button.appendChild(meta);
                }

                // Prevent the input from blurring before the click registers.
                button.addEventListener('mousedown', event => event.preventDefault());
                button.addEventListener('click', () => selectItem(item));

                optionsBox.appendChild(button);
                optionRows.push({ item, button });
            });

            if (found.length > MAX_OPTIONS) {
                const more = document.createElement('div');
                more.className = 'catalog-option-more';
                more.textContent = 'Showing ' + MAX_OPTIONS + ' of ' + found.length + ' \u2014 keep typing to narrow.';
                optionsBox.appendChild(more);
            }
        }

        function openPanel() {
            renderOptions(input.value);
            panel.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            positionPanel();
        }

        input.addEventListener('focus', openPanel);
        input.addEventListener('click', () => {
            if (panel.hidden) openPanel();
        });

        input.addEventListener('input', () => {
            // A typed value is no longer a confirmed selection until picked.
            hidden.value = '';
            if (hint) hint.textContent = defaultHint;
            openPanel();
        });

        input.addEventListener('keydown', event => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (panel.hidden) openPanel();
                if (!optionRows.length) return;
                const delta = event.key === 'ArrowDown' ? 1 : -1;
                const next = activeIndex === -1
                    ? (delta === 1 ? 0 : optionRows.length - 1)
                    : (activeIndex + delta + optionRows.length) % optionRows.length;
                setActive(next, true);
            } else if (event.key === 'Enter') {
                if (!panel.hidden) {
                    event.preventDefault();
                    if (optionRows[activeIndex]) selectItem(optionRows[activeIndex].item);
                }
            } else if (event.key === 'Escape' && !panel.hidden) {
                event.preventDefault();
                closePanel();
            }
        });

        document.addEventListener('click', event => {
            if (!row.contains(event.target)) closePanel();
        });

        row.querySelector('.bulk-delete').addEventListener('click', () => {
            if (allRows().length <= 1) return;
            row.remove();
            updateDeleteButtons();
            hideError();
        });

        updateDeleteButtons();
        return row;
    }

    addRowBtn.addEventListener('click', () => {
        hideError();
        createRow();
    });

    form.addEventListener('input', hideError);
    form.addEventListener('change', hideError);

    form.addEventListener('submit', event => {
        hideError();

        const rows = allRows();
        const filled = rows.filter(rowHasContent);
        if (!filled.length) {
            event.preventDefault();
            showError('Choose at least one catalog product to add.');
            return;
        }

        const seen = new Map();
        for (const row of filled) {
            const rowNumber = rows.indexOf(row) + 1;
            const productInput = row.querySelector('.catalog-product-value');
            const productValue = productInput.value.trim();
            const pickerInput = row.querySelector('.combobox-input');
            const stock = row.querySelector('input[name="stock_quantity[]"]').value.trim();
            const reorder = row.querySelector('input[name="reorder_level[]"]').value.trim();

            const fail = message => {
                event.preventDefault();
                showError('Row ' + rowNumber + ': ' + message);
            };

            if (!/^\d+$/.test(productValue) || parseInt(productValue, 10) <= 0) {
                fail('choose a master catalog product from the list.');
                pickerInput.focus();
                return;
            }
            if (seen.has(productValue)) {
                fail('this product is already selected in row ' + seen.get(productValue) + '.');
                pickerInput.focus();
                return;
            }
            if (!/^\d+$/.test(stock)) {
                fail('initial stock must be a whole number of 0 or more.');
                row.querySelector('input[name="stock_quantity[]"]').focus();
                return;
            }
            if (!/^\d+$/.test(reorder)) {
                fail('low-stock alert level must be a whole number of 0 or more.');
                row.querySelector('input[name="reorder_level[]"]').focus();
                return;
            }

            seen.set(productValue, rowNumber);
        }
    });

    // Start with the same single blank row as the admin bulk form.
    createRow();
})();

// Pre-fill Edit Inventory Item modal
function openEditProductModal(product) {
    const grouped = parseInt(product.group_id, 10) > 0;

    document.getElementById('edit_product_id').value = product.product_id;
    document.getElementById('edit_product_name').value = product.product_name;
    document.getElementById('edit_category_id').value = product.category_id;
    document.getElementById('edit_price').value = product.price;
    document.getElementById('edit_reorder_level').value = product.reorder_level;
    document.getElementById('edit_status').value = product.status;
    setDropzoneImage('editProductDropzone', product.image_url);

    // Admin-managed variant: master fields are read-only at the outlet.
    document.getElementById('edit_product_name').readOnly = grouped;
    document.getElementById('edit_category_id').disabled = grouped;
    document.getElementById('edit_price').readOnly = grouped;
    const imageInput = document.querySelector('#editProductDropzone input[type="file"]');
    if (imageInput) imageInput.disabled = grouped;
    const dropzone = document.getElementById('editProductDropzone');
    dropzone.style.opacity = grouped ? '0.6' : '';
    dropzone.style.pointerEvents = grouped ? 'none' : '';
    document.getElementById('edit_grouped_notice').style.display = grouped ? 'block' : 'none';

    openModal('editProductModal');
}

// Pre-fill Restock / Adjust Stock modal
function openStockModal(product) {
    document.getElementById('stock_product_id').value = product.product_id;
    document.getElementById('stock_product_label').textContent = product.product_name;
    document.getElementById('stock_current_qty').textContent = product.stock_quantity;
    openModal('stockModal');
}

// Inventory search + stock-state filtering
let currentStockFilter = 'all';

function setStockFilter(filter, btn) {
    currentStockFilter = filter;
    document.querySelectorAll('.filter-btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    filterInventory();
}

function filterInventory() {
    const query = document.getElementById('inventorySearch').value.toLowerCase();
    document.querySelectorAll('#inventoryList .item-card').forEach(card => {
        const nameMatch = card.dataset.name.includes(query);
        let filterMatch = true;
        if (currentStockFilter === 'low') filterMatch = (card.dataset.stock === 'low');
        else if (currentStockFilter === 'out') filterMatch = (card.dataset.stock === 'out');
        else if (currentStockFilter === 'inactive') filterMatch = (card.dataset.status === 'inactive');
        card.style.display = (nameMatch && filterMatch) ? 'flex' : 'none';
    });
}

/* ==========================================================================
   Live outlet order queue
   Polls api/fetch_orders.php every 4 seconds. The sidebar badge updates on
   every tab; the cards are rebuilt only when the queue data changes.
   ========================================================================== */
(function () {
    'use strict';

    const POLL_INTERVAL = 4000;
    const ENDPOINT = 'api/fetch_orders.php';
    const badge = document.getElementById('orderQueueCount');
    const queue = document.getElementById('orderQueueList');
    const searchInput = document.getElementById('orderSearch');
    const searchStatus = document.getElementById('orderSearchStatus');
    const searchEmpty = document.getElementById('orderSearchEmpty');

    if (!badge && !queue) {
        return;
    }

    const outletName = queue && queue.dataset.outletName
        ? queue.dataset.outletName
        : 'this outlet';
    let deliveryStaff = [];
    if (queue && queue.dataset.deliveryStaff) {
        try {
            const parsed = JSON.parse(queue.dataset.deliveryStaff);
            if (Array.isArray(parsed)) {
                deliveryStaff = parsed;
            }
        } catch (error) {
            deliveryStaff = [];
        }
    }
    let lastSignature = null;
    let inFlight = false;
    // Items are expanded by default; remember only the orders staff collapse so
    // the choice survives the next poll-driven rebuild.
    const collapsedOrders = new Set();

    function signature(data) {
        return data.orders.map(order => [
            order.order_id,
            order.order_token_label,
            order.order_status,
            order.order_date,
            order.fulfilment_method,
            order.pickup_datetime,
            order.total_amount,
            order.customer_name,
            order.customer_phone,
            order.delivery_id,
            order.delivery_status,
            order.delivery_staff_id,
            order.delivery_staff_name,
            order.hostel_block,
            order.room_number,
            (Array.isArray(order.items) ? order.items : []).map(item => [
                item.product_name,
                item.quantity,
                item.unit_price,
                item.subtotal
            ].join('\u0003')).join('\u0004')
        ].join('\u0001')).join('\u0002')
            + '\u0005' + (Array.isArray(data.delivery_staff) ? data.delivery_staff : [])
                .map(staff => [staff.user_id, staff.fullname].join('\u0001')).join('\u0002');
    }

    function applyCollapsed(card, collapsed) {
        card.classList.toggle('items-collapsed', collapsed);
        const toggle = card.querySelector('.order-toggle');
        if (!toggle) {
            return;
        }
        toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        const count = toggle.dataset.itemCount || '0';
        toggle.textContent = (collapsed ? 'Show Items' : 'Hide Items') + ' (' + count + ')';
    }

    function bindToggle(toggle) {
        if (toggle.dataset.bound === '1') {
            return;
        }
        toggle.dataset.bound = '1';
        toggle.addEventListener('click', () => {
            const orderId = parseInt(toggle.dataset.orderId, 10);
            const card = toggle.closest('.order-card');
            if (!Number.isInteger(orderId) || !card) {
                return;
            }
            const collapsed = !collapsedOrders.has(orderId);
            if (collapsed) {
                collapsedOrders.add(orderId);
            } else {
                collapsedOrders.delete(orderId);
            }
            applyCollapsed(card, collapsed);
        });
    }

    function makeItemsList(order) {
        const list = document.createElement('ul');
        list.className = 'order-items';
        list.id = 'order-items-' + order.order_id;

        const items = Array.isArray(order.items) ? order.items : [];
        if (items.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'order-items-empty';
            empty.textContent = 'No item details available.';
            list.appendChild(empty);
            return list;
        }

        items.forEach(item => {
            const row = document.createElement('li');

            const name = document.createElement('span');
            name.className = 'order-item-name';
            name.textContent = item.product_name;

            const qty = document.createElement('span');
            qty.className = 'order-item-qty';
            qty.textContent = '\u00d7' + item.quantity;

            const price = document.createElement('span');
            price.className = 'order-item-price';
            price.textContent = 'RM ' + item.subtotal;

            row.append(name, qty, price);
            list.appendChild(row);
        });

        return list;
    }

    function makeHiddenInput(name, value) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        return input;
    }

    function makeCard(order) {
        const card = document.createElement('div');
        card.className = 'item-card order-card';
        card.dataset.orderId = String(order.order_id);
        card.dataset.orderToken = order.order_token_label || '';
        const tokenLabel = order.order_token_label || '---';
        const isDelivery = order.fulfilment_method === 'Delivery';
        const deliveryStatus = order.delivery_status || null;
        const canAssign = isDelivery && order.order_status === 'Ready'
            && (deliveryStatus === 'Pending' || deliveryStatus === 'Assigned');
        const canCancel = !(isDelivery && (deliveryStatus === 'Out_Of_Delivery' || deliveryStatus === 'Delivered'));

        const info = document.createElement('div');
        info.className = 'item-info';

        const heading = document.createElement('h3');
        heading.append('Order #' + tokenLabel + ' \u2014 ' + order.customer_name + ' ');
        const statusBadge = document.createElement('span');
        statusBadge.className = 'badge ' + (order.order_status === 'Ready' ? 'badge-active' : 'badge-low');
        statusBadge.textContent = order.order_status === 'Pending' ? 'Pending prepare' : order.order_status;
        heading.appendChild(statusBadge);

        if (isDelivery && deliveryStatus) {
            const deliveryBadge = document.createElement('span');
            deliveryBadge.className = 'badge ' + (
                deliveryStatus === 'Delivered' ? 'badge-active'
                    : (deliveryStatus === 'Pending' ? 'badge-muted' : 'badge-low')
            );
            deliveryBadge.textContent = 'Delivery: ' + (order.delivery_status_label || deliveryStatus);
            heading.appendChild(document.createTextNode(' '));
            heading.appendChild(deliveryBadge);
        }

        const details = document.createElement('p');
        details.append('Method: ');
        const method = document.createElement('strong');
        method.textContent = order.fulfilment_method;
        details.append(method, ' \u2022 Total: ');
        const total = document.createElement('strong');
        total.textContent = 'RM ' + order.total_amount;
        details.append(total, ' \u2022 Placed: ', order.order_date);

        const nodes = [heading, details];

        if (isDelivery && order.hostel_block) {
            const deliveryLine = document.createElement('p');
            deliveryLine.className = 'order-delivery-line';
            deliveryLine.append('Deliver to: ');
            const address = document.createElement('strong');
            address.textContent = order.hostel_block + ', Room ' + order.room_number;
            deliveryLine.append(address);
            if (order.customer_phone) {
                deliveryLine.append(' \u2022 Phone: ');
                const phone = document.createElement('strong');
                phone.textContent = order.customer_phone;
                deliveryLine.append(phone);
            }
            deliveryLine.append(' \u2022 Courier: ');
            const courier = document.createElement('strong');
            courier.textContent = order.delivery_staff_name || 'Not assigned';
            deliveryLine.append(courier);
            nodes.push(deliveryLine);
        }

        if (!isDelivery && order.pickup_label) {
            const pickupLine = document.createElement('p');
            pickupLine.className = 'order-delivery-line';
            pickupLine.append('Pickup: ');
            const when = document.createElement('strong');
            when.textContent = order.pickup_label;
            pickupLine.appendChild(when);
            nodes.push(pickupLine);
        }

        const items = Array.isArray(order.items) ? order.items : [];
        nodes.push(makeItemsList(order));
        info.append(...nodes);

        const actions = document.createElement('div');
        actions.className = 'card-actions';

        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'btn-outline order-toggle';
        toggle.dataset.orderId = String(order.order_id);
        toggle.dataset.itemCount = String(items.length);
        toggle.setAttribute('aria-expanded', 'true');
        toggle.setAttribute('aria-controls', 'order-items-' + order.order_id);
        actions.appendChild(toggle);

        if (order.order_status === 'Pending') {
            const form = document.createElement('form');
            form.method = 'POST';
            form.append(
                makeHiddenInput('csrf_token', CSRF_TOKEN),
                makeHiddenInput('action', 'update_order_status'),
                makeHiddenInput('order_id', order.order_id),
                makeHiddenInput('order_status', 'Ready')
            );
            const button = document.createElement('button');
            button.type = 'submit';
            button.className = 'btn-quick';
            button.textContent = 'Mark Ready';
            form.appendChild(button);
            actions.appendChild(form);
        } else if (order.order_status === 'Ready' && canAssign) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.className = 'assign-form';
            form.append(
                makeHiddenInput('csrf_token', CSRF_TOKEN),
                makeHiddenInput('action', 'assign_delivery'),
                makeHiddenInput('delivery_id', order.delivery_id)
            );

            const select = document.createElement('select');
            select.name = 'staff_delivery_id';
            select.className = 'assign-select';
            select.required = true;

            const placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.disabled = true;
            placeholder.selected = !order.delivery_staff_id;
            placeholder.textContent = deliveryStaff.length ? 'Choose courier' : 'No delivery staff';
            select.appendChild(placeholder);

            deliveryStaff.forEach(staff => {
                const option = document.createElement('option');
                option.value = String(staff.user_id);
                option.textContent = staff.fullname;
                option.selected = Number(order.delivery_staff_id) === Number(staff.user_id);
                select.appendChild(option);
            });
            form.appendChild(select);

            const button = document.createElement('button');
            button.type = 'submit';
            button.className = 'btn-quick';
            button.textContent = order.delivery_staff_id ? 'Reassign' : 'Assign Courier';
            button.disabled = deliveryStaff.length === 0;
            form.appendChild(button);
            actions.appendChild(form);
        } else if (order.order_status === 'Ready' && !isDelivery) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.append(
                makeHiddenInput('csrf_token', CSRF_TOKEN),
                makeHiddenInput('action', 'update_order_status'),
                makeHiddenInput('order_id', order.order_id),
                makeHiddenInput('order_status', 'Completed')
            );
            const button = document.createElement('button');
            button.type = 'submit';
            button.className = 'btn-quick';
            button.textContent = 'Complete Handover';
            form.appendChild(button);
            actions.appendChild(form);
        }

        // Staff-initiated cancellation restores stock server-side; confirm first.
        if (canCancel) {
            const cancelForm = document.createElement('form');
            cancelForm.method = 'POST';
            cancelForm.append(
                makeHiddenInput('csrf_token', CSRF_TOKEN),
                makeHiddenInput('action', 'cancel_order'),
                makeHiddenInput('order_id', order.order_id)
            );
            cancelForm.addEventListener('submit', function (event) {
                if (!window.confirm('Cancel order #' + tokenLabel + ' and restore its stock?')) {
                    event.preventDefault();
                }
            });

            const cancelBtn = document.createElement('button');
            cancelBtn.type = 'submit';
            cancelBtn.className = 'btn-quick btn-cancel';
            cancelBtn.textContent = 'Cancel Order';

            cancelForm.appendChild(cancelBtn);
            actions.appendChild(cancelForm);
        }

        card.append(info, actions);
        bindToggle(toggle);
        applyCollapsed(card, collapsedOrders.has(order.order_id));
        return card;
    }

    let activeTokenQuery = '';

    function applyOrderFilter() {
        if (!queue) {
            return;
        }

        activeTokenQuery = searchInput
            ? searchInput.value.trim().replace(/^#\s*/, '')
            : '';

        const cards = Array.from(queue.querySelectorAll('.order-card'));
        let visibleCount = 0;

        cards.forEach(card => {
            const matches = !activeTokenQuery
                || (card.dataset.orderToken || '').indexOf(activeTokenQuery) !== -1;
            card.hidden = !matches;
            if (matches) {
                visibleCount++;
            }
        });

        // The queue itself is empty: let the existing "no active orders"
        // message show and suppress search-specific feedback.
        if (cards.length === 0) {
            if (searchStatus) {
                searchStatus.hidden = true;
                searchStatus.textContent = '';
            }
            if (searchEmpty) {
                searchEmpty.hidden = true;
                searchEmpty.textContent = '';
            }
            return;
        }

        if (!activeTokenQuery) {
            if (searchStatus) {
                searchStatus.hidden = true;
                searchStatus.textContent = '';
            }
            if (searchEmpty) {
                searchEmpty.hidden = true;
                searchEmpty.textContent = '';
            }
            return;
        }

        if (searchStatus) {
            const showCount = visibleCount > 0;
            searchStatus.hidden = !showCount;
            searchStatus.textContent = showCount
                ? 'Showing ' + visibleCount + ' of ' + cards.length + ' active orders'
                : '';
        }

        if (searchEmpty) {
            const noMatches = visibleCount === 0;
            searchEmpty.hidden = !noMatches;
            searchEmpty.textContent = noMatches
                ? 'No active orders match token #' + activeTokenQuery + '.'
                : '';
        }
    }

    function render(data) {
        if (badge) {
            badge.textContent = String(data.count);
        }
        if (queue) {
            if (Array.isArray(data.delivery_staff)) {
                deliveryStaff = data.delivery_staff;
            }
        } else {
            return;
        }

        const nextSignature = signature(data);
        if (nextSignature === lastSignature) {
            return;
        }
        lastSignature = nextSignature;

        if (data.orders.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'queue-empty';
            empty.textContent = 'No pending or ready orders for ' + outletName + ' right now.';
            queue.replaceChildren(empty);
            applyOrderFilter();
            return;
        }

        const fragment = document.createDocumentFragment();
        data.orders.forEach(order => fragment.appendChild(makeCard(order)));
        queue.replaceChildren(fragment);
        applyOrderFilter();
    }

    async function poll() {
        if (inFlight) {
            return;
        }
        inFlight = true;

        try {
            const response = await fetch(ENDPOINT, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            if (!response.ok) {
                return;
            }
            const data = await response.json();
            if (!data || !Array.isArray(data.orders)) {
                return;
            }
            render(data);
        } catch (error) {
            // Keep the last rendered queue; the next tick retries.
        } finally {
            inFlight = false;
        }
    }

    // The first paint is PHP-rendered; wire up its toggles and any restored
    // search text before polling.
    if (searchInput) {
        searchInput.addEventListener('input', applyOrderFilter);
    }
    if (queue) {
        queue.querySelectorAll('.order-toggle').forEach(bindToggle);
    }
    applyOrderFilter();

    poll();
    setInterval(() => {
        if (!document.hidden) {
            poll();
        }
    }, POLL_INTERVAL);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            poll();
        }
    });
})();
