// Pre-fill Edit Outlet Modal
function openEditOutletModal(outlet) {
    document.getElementById('edit_outlet_id').value = outlet.outlet_id;
    document.getElementById('edit_outlet_name').value = outlet.outlet_name;
    document.getElementById('edit_location').value = outlet.location || outlet.location_description || '';
    document.getElementById('edit_contact_number').value = outlet.contact_number || '';
    document.getElementById('edit_status').value = outlet.status || 'Active';

    // Split "08:00 AM - 10:00 PM" into Open and Close time inputs
    let openVal = '', closeVal = '';
    if (outlet.operating_hours && outlet.operating_hours.includes('-')) {
        const parts = outlet.operating_hours.split('-');
        openVal = parseTo24Hour(parts[0]);
        closeVal = parseTo24Hour(parts[1]);
    }
    document.getElementById('edit_open_time').value = openVal;
    document.getElementById('edit_close_time').value = closeVal;

    const editForm = document.getElementById('editOutletForm');
    document.getElementById('edit_pickup_enabled').checked = outletFulfillmentEnabled(outlet.pickup_enabled);
    document.getElementById('edit_delivery_enabled').checked = outletFulfillmentEnabled(outlet.delivery_enabled);
    if (editForm) {
        setFulfillmentError(editForm, false);
    }

    openModal('editOutletModal');
}

// Missing/null flags (pre-migration data) default to enabled.
function outletFulfillmentEnabled(value) {
    if (value === undefined || value === null || value === '') return true;
    return Number(value) === 1;
}

function setFulfillmentError(form, visible) {
    const error = form.querySelector('.fulfillment-error');
    if (error) {
        error.hidden = !visible;
    }
}

function wireOutletFulfillmentForm(formId) {
    const form = document.getElementById(formId);
    if (!form) return;

    const toggles = Array.from(form.querySelectorAll('input[name="pickup_enabled"], input[name="delivery_enabled"]'));
    if (!toggles.length) return;

    toggles.forEach(function (input) {
        input.addEventListener('change', function () {
            if (toggles.some(function (toggle) { return toggle.checked; })) {
                setFulfillmentError(form, false);
            }
        });
    });

    form.addEventListener('submit', function (event) {
        if (toggles.some(function (toggle) { return toggle.checked; })) {
            return;
        }
        event.preventDefault();
        setFulfillmentError(form, true);
        toggles[0].focus();
    });

    setFulfillmentError(form, false);
}

wireOutletFulfillmentForm('addOutletForm');
wireOutletFulfillmentForm('editOutletForm');

// Helper: Convert "8 am" or "08:00 AM" to "08:00" for <input type="time">
function parseTo24Hour(timeStr) {
    if (!timeStr) return '';
    const match = timeStr.trim().match(/^(\d{1,2})(?::(\d{2}))?\s*(am|pm)?$/i);
    if (!match) return '';

    let hours = parseInt(match[1], 10);
    const minutes = match[2] || '00';
    const period = match[3] ? match[3].toLowerCase() : null;

    if (period === 'pm' && hours < 12) hours += 12;

    if (period === 'am' && hours === 12) hours = 0;

    return String(hours).padStart(2, '0') + ':' + minutes;
}

// Show the outlet picker only for roles that are bound to one branch.
function toggleStaffOutletGroup(roleSelectId, groupId, selectId) {
    const roleSelect = document.getElementById(roleSelectId);
    const outletGroup = document.getElementById(groupId);
    const outletSelect = document.getElementById(selectId);
    if (!roleSelect || !outletGroup) return;
    const role = roleSelect.value;
    const needsOutlet = (role === 'Staff' || role === 'Delivery');
    outletGroup.style.display = needsOutlet ? 'block' : 'none';
    if (outletSelect) {
        outletSelect.required = needsOutlet;
    }
}

// Hide Outlet Dropdown if 'Superadmin' role is selected (Add Staff modal)
function toggleOutletDropdown() {
    toggleStaffOutletGroup('staff_role_select', 'outlet_assign_group', 'staff_outlet_select');
}

// Same toggle for the Edit Staff modal
function toggleEditStaffOutlet() {
    toggleStaffOutletGroup('edit_staff_role_select', 'edit_staff_outlet_group', 'edit_staff_outlet_select');
}

// Pre-fill Edit Staff Modal
function openEditStaffModal(staff) {
    document.getElementById('edit_staff_user_id').value = staff.user_id;
    document.getElementById('edit_staff_fullname').value = staff.fullname || '';
    document.getElementById('edit_staff_username').value = staff.username || '';
    document.getElementById('edit_staff_email').value = staff.email || '';
    document.getElementById('edit_staff_phone').value = staff.phone_number || '';
    document.getElementById('edit_staff_password').value = '';
    document.getElementById('edit_staff_role_select').value = staff.role || 'Staff';
    document.getElementById('edit_staff_outlet_select').value = staff.outlet_id || '';

    toggleEditStaffOutlet();
    openModal('editStaffModal');
}

// --- BULK ADD PRODUCTS -----------------------------------------------------

document.addEventListener('DOMContentLoaded', () => {
    const addButton = document.getElementById('addBulkRowBtn');
    if (addButton) addButton.addEventListener('click', createBulkRow);

    const form = document.getElementById('bulkAddForm');
    if (!form) return;

    // `novalidate` is set on the form so every failure uses the one inline
    // alert at the top of the modal instead of native browser tooltips.
    form.addEventListener('submit', validateBulkForm);

    // Clear the message as soon as the user changes anything in the form.
    form.addEventListener('input', hideBulkError);
    form.addEventListener('change', hideBulkError);
    form.addEventListener('click', event => {
        if (event.target.closest('button')) hideBulkError();
    });
});

// --- BULK ADD VALIDATION ---------------------------------------------------

function showBulkError(message) {
    const box = document.getElementById('bulkError');
    if (!box) return;
    box.textContent = message;
    box.hidden = false;
}

function hideBulkError() {
    const box = document.getElementById('bulkError');
    if (!box || box.hidden) return;
    box.textContent = '';
    box.hidden = true;
}

function bulkRowHasContent(row) {
    const values = [
        row.querySelector('input[name="product_name[]"]').value.trim(),
        row.querySelector('input[name="variant_name[]"]').value.trim(),
        row.querySelector('input[name="price[]"]').value.trim(),
        row.querySelector('[data-combobox="category"] .combobox-value').value.trim(),
        row.querySelector('[data-combobox="group"] .combobox-value').value.trim()
    ];
    const file = row.querySelector('input[type="file"]');
    const hasImage = file && file.files && file.files.length > 0;
    return !!(values.some(Boolean) || hasImage);
}

function validateBulkForm(event) {
    hideBulkError();

    const rows = Array.from(document.querySelectorAll('#bulkRows .bulk-row'));
    const filled = rows.filter(bulkRowHasContent);

    if (!filled.length) {
        event.preventDefault();
        showBulkError('Add at least one product before saving.');
        return;
    }

    function fail(row, message) {
        event.preventDefault();
        showBulkError('Row ' + (rows.indexOf(row) + 1) + ': ' + message);
    }

    for (const row of filled) {
        const grouped = bulkGroupSelected(row);
        const name = row.querySelector('input[name="product_name[]"]').value.trim();
        const variant = row.querySelector('input[name="variant_name[]"]').value.trim();
        const price = row.querySelector('input[name="price[]"]').value.trim();
        const priceValue = Number(price);

        if (grouped) {
            // The name field is derived from group + variant, so only the
            // variant itself needs to be supplied by the user.
            if (!variant) {
                fail(row, 'variant / flavour name is required for a grouped product.');
                return;
            }
        } else {
            if (!name) {
                fail(row, 'product name is required.');
                return;
            }
            const category = row.querySelector('[data-combobox="category"] .combobox-value').value.trim();
            if (!category || category === 'id:0') {
                fail(row, 'category is required.');
                return;
            }
        }

        if (price === '' || !Number.isFinite(priceValue)) {
            fail(row, 'a valid price is required.');
            return;
        }
        if (priceValue < 0) {
            fail(row, 'price cannot be negative.');
            return;
        }
    }
}

// Names typed into "+ Create ..." are kept client-side so other rows in the
// same batch can select them immediately; the server de-duplicates by name.
const bulkCreated = { category: [], group: [] };

function bulkOptions(kind) {
    const source = kind === 'category' ? (window.CATEGORIES || []) : (window.PRODUCT_GROUPS || []);
    const base = source.map(item => kind === 'category'
        ? { id: parseInt(item.category_id, 10), label: item.category_name, isNew: false }
        : { id: parseInt(item.group_id, 10), label: item.group_name, isNew: false });
    return base.concat(bulkCreated[kind] || []);
}

function bulkComboValue(combo) {
    return combo.querySelector('.combobox-value').value.trim();
}

function bulkGroupSelected(row) {
    const combo = row.querySelector('[data-combobox="group"]');
    const value = combo ? bulkComboValue(combo) : '';
    return value !== '' && value !== 'id:0';
}

function updateBulkDerivedName(row) {
    if (!bulkGroupSelected(row)) return; // standalone names belong to the user
    const groupCombo = row.querySelector('[data-combobox="group"]');
    const groupLabel = groupCombo.querySelector('.combobox-input').value.trim();
    const variant = row.querySelector('input[name="variant_name[]"]').value.trim();
    row.querySelector('.bulk-name').value = variant ? (groupLabel + ' ' + variant) : groupLabel;
}

function onBulkGroupChange(combo) {
    const row = combo.closest('.bulk-row');
    if (!row) return;
    const grouped = bulkGroupSelected(row);
    row.querySelector('.bulk-variant-field').hidden = !grouped;
    row.querySelector('.bulk-name').readOnly = grouped;
    updateBulkDerivedName(row);
}

function initBulkCombobox(combo, kind) {
    const input = combo.querySelector('.combobox-input');
    const hiddenInput = combo.querySelector('.combobox-value');
    const panel = combo.querySelector('.combobox-panel');
    const optionsBox = combo.querySelector('.combobox-options');
    const createButton = combo.querySelector('.combobox-create');

    function renderOptions(query) {
        optionsBox.textContent = '';
        const needle = (query || '').trim().toLowerCase();
        const matches = bulkOptions(kind).filter(item =>
            !needle || item.label.toLowerCase().includes(needle));

        if (!matches.length) {
            const empty = document.createElement('div');
            empty.className = 'combobox-empty';
            empty.textContent = 'No matches \u2014 use + Create';
            optionsBox.appendChild(empty);
            return;
        }

        matches.forEach(item => {
            const option = document.createElement('button');
            option.type = 'button';
            option.className = 'combobox-option';
            option.textContent = item.label;
            // Prevent blur before the click registers.
            option.addEventListener('mousedown', event => event.preventDefault());
            option.addEventListener('click', () => {
                input.value = item.label;
                hiddenInput.value = item.isNew ? 'name:' + item.label : 'id:' + item.id;
                panel.hidden = true;
                onBulkGroupChange(combo);
            });
            optionsBox.appendChild(option);
        });
    }

    function closePanel() {
        panel.hidden = true;
        panel.classList.remove('drop-up');
    }

    function openPanel(query) {
        renderOptions(query);
        panel.hidden = false;
        // Rows live in a scrollable box; flip the menu above the input when
        // there is not enough room below before the box clips it.
        const bounds = document.getElementById('bulkRows').getBoundingClientRect();
        const rect = panel.getBoundingClientRect();
        const roomAbove = rect.top - bounds.top;
        panel.classList.toggle('drop-up', rect.bottom > bounds.bottom && roomAbove > rect.height);
    }

    input.addEventListener('focus', () => openPanel(''));

    input.addEventListener('input', () => {
        // A typed value is no longer a confirmed selection until picked/created.
        hiddenInput.value = '';
        openPanel(input.value);
        onBulkGroupChange(combo);
    });

    input.addEventListener('keydown', event => {
        if (event.key === 'Escape') closePanel();
    });

    createButton.addEventListener('mousedown', event => event.preventDefault());
    createButton.addEventListener('click', () => {
        const name = input.value.trim();
        if (!name) {
            input.focus();
            return;
        }
        const existing = bulkOptions(kind).find(item =>
            item.label.toLowerCase() === name.toLowerCase());
        if (existing) {
            input.value = existing.label;
            hiddenInput.value = existing.isNew ? 'name:' + existing.label : 'id:' + existing.id;
        } else {
            bulkCreated[kind].push({ id: 0, label: name, isNew: true });
            input.value = name;
            hiddenInput.value = 'name:' + name;
        }
        closePanel();
        onBulkGroupChange(combo);
    });

    // One listener per combobox keeps the component self-contained; panels are
    // cheap and the listener exits immediately for unrelated clicks.
    document.addEventListener('click', event => {
        if (!combo.contains(event.target)) closePanel();
    });
}

function updateBulkDeleteButtons() {
    const rows = document.querySelectorAll('#bulkRows .bulk-row');
    rows.forEach((row, index) => {
        const button = row.querySelector('.bulk-delete');
        // Keep the button's 32px slot so every row's image column lines up,
        // even when the first row cannot be deleted.
        const unavailable = rows.length <= 1 || index === 0;
        button.style.visibility = unavailable ? 'hidden' : 'visible';
        button.disabled = unavailable;
    });
}

function createBulkRow() {
    const template = document.getElementById('bulkRowTemplate');
    const rows = document.getElementById('bulkRows');
    if (!template || !rows) return null;

    const row = template.content.firstElementChild.cloneNode(true);
    rows.appendChild(row);

    row.querySelectorAll('[data-combobox]').forEach(combo => {
        initBulkCombobox(combo, combo.dataset.combobox);
    });
    const zone = row.querySelector('.bulk-thumb');
    initDropzone(zone);

    row.querySelector('.bulk-thumb-clear').addEventListener('click', event => {
        // Don't let the click bubble into the dropzone's click-to-browse.
        event.stopPropagation();
        const fileInput = zone.querySelector('input[type="file"]');
        if (fileInput) fileInput.value = '';
        setDropzoneImage(zone, '');
    });

    row.querySelector('.bulk-delete').addEventListener('click', () => {
        if (document.querySelectorAll('#bulkRows .bulk-row').length <= 1) return;
        row.remove();
        updateBulkDeleteButtons();
    });
    row.querySelector('input[name="variant_name[]"]').addEventListener('input', () => {
        updateBulkDerivedName(row);
    });

    updateBulkDeleteButtons();
    return row;
}

function resetBulkRows() {
    const rows = document.getElementById('bulkRows');
    if (!rows) return;
    rows.textContent = '';
    createBulkRow();
}

function openBulkAddModal() {
    resetBulkRows();
    openModal('bulkAddModal');
}

// Per-product "Add Variant" action: open the bulk form with the group picked.
function openBulkAddWithGroup(groupId) {
    openBulkAddModal();
    const id = parseInt(groupId, 10) || 0;
    const group = (window.PRODUCT_GROUPS || []).find(g => parseInt(g.group_id, 10) === id);
    const row = document.querySelector('#bulkRows .bulk-row');
    if (!group || !row) return;

    const combo = row.querySelector('[data-combobox="group"]');
    combo.querySelector('.combobox-input').value = group.group_name;
    combo.querySelector('.combobox-value').value = 'id:' + id;
    onBulkGroupChange(combo);
    row.querySelector('input[name="variant_name[]"]').focus();
}

// Keep product master fields consistent with the chosen group.
function toggleEditGroupFields() {
    const groupId = parseInt(document.getElementById('edit_master_group_id').value, 10) || 0;
    const grouped = groupId > 0;
    const variantField = document.getElementById('edit_master_variant_field');
    const nameInput = document.getElementById('edit_master_product_name');
    const categorySelect = document.getElementById('edit_master_category_id');

    variantField.style.display = grouped ? 'block' : 'none';
    document.getElementById('edit_master_variant_name').required = grouped;
    nameInput.readOnly = grouped;
    categorySelect.disabled = grouped;

    if (grouped) {
        const group = (window.PRODUCT_GROUPS || []).find(g => parseInt(g.group_id, 10) === groupId);
        if (group) {
            categorySelect.value = group.category_id;
            const variant = document.getElementById('edit_master_variant_name').value.trim();
            nameInput.value = variant ? (group.group_name + ' ' + variant) : group.group_name;
        }
    }
}

// Pre-fill Edit Master Product modal
function openEditMasterProductModal(product) {
    document.getElementById('edit_master_product_id').value = product.product_id;
    document.getElementById('edit_master_group_id').value = parseInt(product.group_id, 10) || 0;

    const variantName = product.variant_name || '';
    document.getElementById('edit_master_variant_name').value = variantName;
    document.getElementById('edit_master_category_id').value = product.category_id;
    document.getElementById('edit_master_price').value = product.price;
    setDropzoneImage('editMasterDropzone', product.image_url);

    toggleEditGroupFields();
    // Restore the exact current display name once readonly mode is applied.
    document.getElementById('edit_master_product_name').value = product.product_name;

    openModal('editMasterProductModal');
}

function openEditProductGroupModal(groupId) {
    const id = parseInt(groupId, 10) || 0;
    const group = (window.PRODUCT_GROUPS || []).find(g => parseInt(g.group_id, 10) === id);
    if (!group) return;

    document.getElementById('edit_group_id').value = group.group_id;
    document.getElementById('edit_group_name').value = group.group_name;
    document.getElementById('edit_group_category_id').value = group.category_id;
    setDropzoneImage('editGroupDropzone', group.image_url);
    openModal('editProductGroupModal');
}

// Build and open the per-branch stock breakdown for one master product.
function openProductBranches(productId, productName) {
    const rows = (window.BRANCH_STOCK && window.BRANCH_STOCK[productId])
        ? window.BRANCH_STOCK[productId]
        : [];

    document.getElementById('branchStockTitle').textContent = productName + ' \u2014 Branch Stock';
    const body = document.getElementById('branchStockBody');

    if (!rows.length) {
        body.innerHTML = '<p class="branch-stock-empty">This product is not carried by any branch yet. Outlet staff can add it from the catalog.</p>';
        openModal('branchStockModal');
        return;
    }

    let html = '<table class="log-table compact-table"><thead><tr>' +
        '<th>Branch</th><th>Stock</th><th>Reorder At</th><th>State</th>' +
        '</tr></thead><tbody>';

    rows.forEach(row => {
        const qty = parseInt(row.stock_quantity, 10) || 0;
        const reorder = parseInt(row.reorder_level, 10) || 0;

        let stateLabel = 'In stock';
        let stateBadge = 'badge-active';
        if (qty === 0) {
            stateLabel = 'Out of stock';
            stateBadge = 'badge-out';
        } else if (qty <= reorder) {
            stateLabel = 'Low stock';
            stateBadge = 'badge-low';
        }

        const isAvailable = row.status === 'Active';
        const availabilityLabel = isAvailable ? 'Available' : 'Unavailable';
        const availabilityBadge = isAvailable ? 'badge-active' : 'badge-muted';

        html += '<tr>' +
            '<td><a href="?tab=inventories&amp;outlet_id=' + encodeURIComponent(row.outlet_id) + '">' +
                escapeHtml(row.outlet_name) + '</a></td>' +
            '<td>' + qty + ' units</td>' +
            '<td>' + reorder + '</td>' +
            '<td>' +
                '<span class="badge ' + stateBadge + '">' + stateLabel + '</span> ' +
                '<span class="badge ' + availabilityBadge + '">' + availabilityLabel + '</span>' +
            '</td>' +
            '</tr>';
    });

    html += '</tbody></table>';
    body.innerHTML = html;
    openModal('branchStockModal');
}

function escapeHtml(value) {
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}
// --- BULK PRODUCT IMAGES ---------------------------------------------------

const BULK_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const BULK_IMAGE_MAX_BYTES = 5 * 1024 * 1024;

let bulkImageRows = [];
let bulkImagesBusy = false;
let bulkImageComboSeq = 0;
let bulkImageIndexCache = null;
let bulkImageTargetMap = null;

document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('bulkImagesModal');
    if (!modal) return;

    const input = document.getElementById('bulkImagesInput');
    const picker = document.getElementById('bulkImagesPicker');
    const overwrite = document.getElementById('bulkImagesOverwrite');
    const clearBtn = document.getElementById('bulkImagesClearBtn');
    const uploadBtn = document.getElementById('bulkImagesUploadBtn');
    const reloadBtn = document.getElementById('bulkImagesReloadBtn');

    picker.addEventListener('click', event => {
        if (event.target === input || bulkImagesBusy) return;
        input.click();
    });
    picker.addEventListener('keydown', event => {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        event.preventDefault();
        if (!bulkImagesBusy) input.click();
    });

    ['dragenter', 'dragover'].forEach(type => {
        picker.addEventListener(type, event => {
            event.preventDefault();
            event.stopPropagation();
            if (!bulkImagesBusy) picker.classList.add('dragover');
        });
    });
    picker.addEventListener('dragleave', event => {
        event.preventDefault();
        if (event.relatedTarget && picker.contains(event.relatedTarget)) return;
        picker.classList.remove('dragover');
    });
    picker.addEventListener('drop', event => {
        event.preventDefault();
        event.stopPropagation();
        picker.classList.remove('dragover');
        if (bulkImagesBusy) return;
        const files = event.dataTransfer && event.dataTransfer.files;
        if (files && files.length) addBulkImageFiles(files);
    });

    input.addEventListener('change', () => {
        if (input.files && input.files.length) addBulkImageFiles(input.files);
        input.value = '';
    });

    overwrite.addEventListener('change', () => {
        if (bulkImagesBusy) return;
        bulkImageRows.forEach(row => {
            refreshBulkImageRowState(row);
            updateBulkImageRowUI(row);
        });
        hideBulkImagesSummary();
        hideBulkImagesError();
        updateBulkImagesControls();
    });

    clearBtn.addEventListener('click', () => {
        if (bulkImagesBusy) return;
        resetBulkImages(true);
    });

    uploadBtn.addEventListener('click', uploadBulkImages);
    reloadBtn.addEventListener('click', () => window.location.reload());
});

function normalizeBulkImageKey(value) {
    return String(value || '')
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
}

function bulkImageTargets() {
    return window.IMAGE_TARGETS || [];
}

function getBulkImageTargetMap() {
    if (!bulkImageTargetMap) {
        bulkImageTargetMap = new Map();
        bulkImageTargets().forEach(target => bulkImageTargetMap.set(target.key, target));
    }
    return bulkImageTargetMap;
}

function getBulkImageIndex() {
    if (!bulkImageIndexCache) {
        bulkImageIndexCache = bulkImageTargets().map(target => ({
            target: target,
            nameKey: normalizeBulkImageKey(target.name),
            variantKey: target.variant ? normalizeBulkImageKey(target.variant) : ''
        }));
    }
    return bulkImageIndexCache;
}

function findBulkImageTarget(key) {
    return key ? (getBulkImageTargetMap().get(key) || null) : null;
}

function matchBulkImageTarget(fileName) {
    const base = String(fileName || '').replace(/\.[^.]+$/, '').trim();

    // Explicit overrides: id-12 / product-12 for a product, group-3 for a group.
    let match = base.match(/^(?:id|product)[-_ ]?(\d+)$/i);
    if (match) {
        const key = 'product:' + parseInt(match[1], 10);
        if (findBulkImageTarget(key)) {
            return { key: key, state: 'matched', message: 'Matched by product ID' };
        }
        return { key: '', state: 'none', message: 'No product with that ID' };
    }
    match = base.match(/^(?:group|gid)[-_ ]?(\d+)$/i);
    if (match) {
        const key = 'group:' + parseInt(match[1], 10);
        if (findBulkImageTarget(key)) {
            return { key: key, state: 'matched', message: 'Matched by group ID' };
        }
        return { key: '', state: 'none', message: 'No product group with that ID' };
    }

    const needle = normalizeBulkImageKey(base);
    if (!needle) {
        return { key: '', state: 'none', message: 'No matching product or group' };
    }

    const matches = [];
    getBulkImageIndex().forEach(entry => {
        const hit = entry.target.type === 'group'
            ? entry.nameKey === needle
            : (entry.nameKey === needle || (entry.variantKey && entry.variantKey === needle));
        if (hit) matches.push(entry.target);
    });

    if (matches.length === 1) {
        return { key: matches[0].key, state: 'matched', message: 'Matched by filename' };
    }
    if (matches.length > 1) {
        const names = matches.slice(0, 3).map(target =>
            (target.type === 'group' ? 'Group: ' : '') + target.name);
        const suffix = matches.length > 3 ? ' (+' + (matches.length - 3) + ' more)' : '';
        return {
            key: '',
            state: 'ambiguous',
            message: 'Multiple matches: ' + names.join(', ') + suffix + ' \u2014 choose one'
        };
    }
    return { key: '', state: 'none', message: 'No matching product or group' };
}

function addBulkImageFiles(fileList) {
    hideBulkImagesError();
    hideBulkImagesSummary();
    document.getElementById('bulkImagesReloadBtn').hidden = true;

    Array.from(fileList).forEach(file => {
        const lower = file.name.toLowerCase();
        const extOk = /\.(jpe?g|png|webp)$/.test(lower);
        const typeOk = BULK_IMAGE_TYPES.includes(file.type) || (file.type === '' && extOk);
        const objectUrl = typeOk ? URL.createObjectURL(file) : null;

        const row = {
            file: file,
            objectUrl: objectUrl,
            targetKey: '',
            matchState: 'none',
            matchMessage: '',
            invalidReason: '',
            status: 'unmatched',
            message: '',
            el: null,
            input: null,
            statusEl: null,
            removeEl: null
        };

        if (!typeOk) {
            row.invalidReason = 'Only JPG, PNG or WEBP images are allowed.';
        } else if (file.size > BULK_IMAGE_MAX_BYTES) {
            row.invalidReason = 'Image must be 5 MB or smaller.';
        }

        if (!row.invalidReason) {
            const found = matchBulkImageTarget(file.name);
            row.targetKey = found.key;
            row.matchState = found.state;
            row.matchMessage = found.message;
        }

        refreshBulkImageRowState(row);
        buildBulkImageRowElement(row);
        bulkImageRows.push(row);
        document.getElementById('bulkImagesList').appendChild(row.el);
        updateBulkImageRowUI(row);
    });

    updateBulkImagesControls();
}

function refreshBulkImageRowState(row) {
    if (row.status === 'uploaded' || row.status === 'uploading') return;
    if (row.invalidReason) {
        row.status = 'invalid';
        row.message = row.invalidReason;
        return;
    }
    const target = findBulkImageTarget(row.targetKey);
    if (!target) {
        row.status = row.matchState === 'ambiguous' ? 'ambiguous' : 'unmatched';
        row.message = row.matchMessage || 'No matching product or group';
        return;
    }
    const overwrite = document.getElementById('bulkImagesOverwrite').checked;
    if (target.has_image && !overwrite) {
        row.status = 'skip-existing';
        row.message = 'Skipped \u2014 target already has an image';
        return;
    }
    row.status = 'ready';
    row.message = target.has_image ? 'Ready \u2014 will replace existing image' : 'Ready to upload';
}

function buildBulkImageCombobox(row) {
    const combo = document.createElement('div');
    combo.className = 'combobox bulk-images-combobox';

    const field = document.createElement('div');
    field.className = 'combobox-field';

    const input = document.createElement('input');
    input.type = 'text';
    input.className = 'combobox-input bulk-images-combo-input';
    input.placeholder = 'Search product or group';
    input.autocomplete = 'off';
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-label', 'Target for ' + row.file.name);

    const panel = document.createElement('div');
    panel.className = 'combobox-panel';
    panel.hidden = true;
    bulkImageComboSeq++;
    panel.id = 'bulkImagePanel-' + bulkImageComboSeq;
    input.setAttribute('aria-controls', panel.id);

    const optionsBox = document.createElement('div');
    optionsBox.className = 'combobox-options';
    optionsBox.id = panel.id + '-options';
    optionsBox.setAttribute('role', 'listbox');
    optionsBox.setAttribute('aria-label', 'Products and product groups');
    panel.appendChild(optionsBox);

    const chevron = document.createElement('span');
    chevron.className = 'combobox-chevron';
    chevron.setAttribute('aria-hidden', 'true');
    chevron.innerHTML = '&#9662;';

    field.appendChild(input);
    field.appendChild(chevron);
    combo.appendChild(field);
    combo.appendChild(panel);

    const initialTarget = findBulkImageTarget(row.targetKey);
    if (initialTarget) input.value = initialTarget.name;

    const MAX_OPTIONS = 50;
    let activeIndex = -1;
    let optionRows = [];

    function matches(target, query) {
        const terms = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
        if (!terms.length) return true;
        const haystack = [
            target.name,
            target.variant || '',
            target.type === 'group' ? 'product group shared image' : 'product standalone'
        ].join(' ').toLowerCase();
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
        const scrollBox = combo.closest('.bulk-images-body');
        const bounds = (scrollBox || document.getElementById('bulkImagesModal')).getBoundingClientRect();
        const rect = panel.getBoundingClientRect();
        const roomAbove = rect.top - bounds.top;
        panel.classList.toggle('drop-up', rect.bottom > bounds.bottom && roomAbove > rect.height);
    }

    function applyTargetChange() {
        if (bulkImagesBusy) return;
        refreshBulkImageRowState(row);
        updateBulkImageRowUI(row);
        hideBulkImagesError();
        hideBulkImagesSummary();
        document.getElementById('bulkImagesReloadBtn').hidden = true;
        updateBulkImagesControls();
    }

    function selectTarget(target) {
        input.value = target.name;
        row.targetKey = target.key;
        row.matchState = 'matched';
        row.matchMessage = 'Selected from the list';
        closePanel();
        applyTargetChange();
    }

    function renderOptions(query) {
        optionsBox.textContent = '';
        optionRows = [];
        activeIndex = -1;

        const found = bulkImageTargets().filter(target => matches(target, query));
        if (!found.length) {
            const empty = document.createElement('div');
            empty.className = 'combobox-empty';
            empty.textContent = 'No product or group matches this search.';
            optionsBox.appendChild(empty);
            return;
        }

        found.slice(0, MAX_OPTIONS).forEach(target => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'combobox-option catalog-option';
            button.setAttribute('role', 'option');

            const main = document.createElement('span');
            main.className = 'catalog-option-main';
            const name = document.createElement('span');
            name.className = 'catalog-option-name';
            name.textContent = target.name;
            const state = document.createElement('span');
            state.className = 'catalog-option-price';
            state.textContent = target.has_image ? 'Has image' : 'No image';
            main.appendChild(name);
            main.appendChild(state);
            button.appendChild(main);

            const meta = document.createElement('span');
            meta.className = 'catalog-option-meta';
            meta.textContent = target.type === 'group'
                ? 'Product group \u00b7 shared group image'
                : (target.variant ? 'Product \u00b7 Variant: ' + target.variant : 'Standalone product');
            button.appendChild(meta);

            // Prevent the input from blurring before the click registers.
            button.addEventListener('mousedown', event => event.preventDefault());
            button.addEventListener('click', () => selectTarget(target));

            optionsBox.appendChild(button);
            optionRows.push({ target: target, button: button });
        });

        if (found.length > MAX_OPTIONS) {
            const more = document.createElement('div');
            more.className = 'catalog-option-more';
            more.textContent = 'Showing ' + MAX_OPTIONS + ' of ' + found.length +
                ' \u2014 keep typing to narrow.';
            optionsBox.appendChild(more);
        }
    }

    function openPanel() {
        if (bulkImagesBusy || row.invalidReason || row.status === 'uploaded') return;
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
        if (bulkImagesBusy || row.status === 'uploaded') return;
        // A typed value is no longer a confirmed selection until picked.
        row.targetKey = '';
        row.matchState = 'none';
        row.matchMessage = 'Choose a target from the list or remove this file';
        applyTargetChange();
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
                if (optionRows[activeIndex]) selectTarget(optionRows[activeIndex].target);
            }
        } else if (event.key === 'Escape' && !panel.hidden) {
            event.preventDefault();
            closePanel();
        }
    });

    input.addEventListener('blur', () => {
        window.setTimeout(() => {
            if (!combo.contains(document.activeElement)) closePanel();
        }, 0);
    });

    document.addEventListener('click', event => {
        if (!combo.contains(event.target)) closePanel();
    });

    return { combo: combo, input: input, panel: panel };
}

function buildBulkImageRowElement(row) {
    const el = document.createElement('div');
    el.className = 'bulk-images-row';

    const thumb = document.createElement('div');
    thumb.className = 'bulk-images-thumb';
    if (row.objectUrl) {
        const img = document.createElement('img');
        img.src = row.objectUrl;
        img.alt = '';
        thumb.appendChild(img);
    } else {
        const placeholder = document.createElement('span');
        placeholder.textContent = '?';
        placeholder.setAttribute('aria-hidden', 'true');
        thumb.appendChild(placeholder);
    }

    const info = document.createElement('div');
    info.className = 'bulk-images-info';
    const name = document.createElement('strong');
    name.className = 'bulk-images-name';
    name.textContent = row.file.name;
    name.title = row.file.name;
    const status = document.createElement('span');
    status.className = 'bulk-images-status';
    info.appendChild(name);
    info.appendChild(status);

    const picker = buildBulkImageCombobox(row);

    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'bulk-images-remove';
    remove.setAttribute('aria-label', 'Remove ' + row.file.name);
    remove.title = 'Remove this file';
    remove.innerHTML = '&times;';
    remove.addEventListener('click', () => {
        if (bulkImagesBusy) return;
        removeBulkImageRow(row);
    });

    el.appendChild(thumb);
    el.appendChild(info);
    el.appendChild(picker.combo);
    el.appendChild(remove);

    row.el = el;
    row.input = picker.input;
    row.panel = picker.panel;
    row.combo = picker.combo;
    row.statusEl = status;
    row.removeEl = remove;
}

function updateBulkImageRowUI(row) {
    if (!row.el) return;
    if (row.statusEl) {
        row.statusEl.textContent = row.message;
        row.statusEl.className = 'bulk-images-status status-' + row.status;
    }
    const locked = bulkImagesBusy || row.status === 'uploaded';
    if (row.input) {
        row.input.disabled = locked || !!row.invalidReason || row.status === 'uploading';
    }
    if (row.removeEl) {
        row.removeEl.disabled = bulkImagesBusy || row.status === 'uploading';
    }
    row.el.dataset.status = row.status;
}

function removeBulkImageRow(row) {
    if (row.objectUrl) URL.revokeObjectURL(row.objectUrl);
    if (row.el && row.el.parentNode) row.el.parentNode.removeChild(row.el);
    bulkImageRows = bulkImageRows.filter(item => item !== row);
    hideBulkImagesError();
    hideBulkImagesSummary();
    document.getElementById('bulkImagesReloadBtn').hidden = true;
    updateBulkImagesControls();
}

function resetBulkImages(resetOverwrite) {
    bulkImageRows.forEach(row => {
        if (row.objectUrl) URL.revokeObjectURL(row.objectUrl);
    });
    bulkImageRows = [];
    const list = document.getElementById('bulkImagesList');
    if (list) list.textContent = '';
    if (resetOverwrite) {
        const overwrite = document.getElementById('bulkImagesOverwrite');
        if (overwrite) overwrite.checked = false;
    }
    hideBulkImagesError();
    hideBulkImagesSummary();
    const reload = document.getElementById('bulkImagesReloadBtn');
    if (reload) reload.hidden = true;
    updateBulkImagesControls();
}

function updateBulkImagesControls() {
    const uploadBtn = document.getElementById('bulkImagesUploadBtn');
    const clearBtn = document.getElementById('bulkImagesClearBtn');
    const input = document.getElementById('bulkImagesInput');
    const overwrite = document.getElementById('bulkImagesOverwrite');
    const picker = document.getElementById('bulkImagesPicker');
    if (!uploadBtn) return;

    const uploadable = bulkImageRows.filter(row =>
        row.status === 'ready' || row.status === 'error').length;

    uploadBtn.disabled = bulkImagesBusy || uploadable === 0;
    if (bulkImagesBusy) {
        uploadBtn.textContent = 'Uploading\u2026';
    } else if (uploadable > 0) {
        uploadBtn.textContent = 'Upload ' + uploadable + ' image' + (uploadable === 1 ? '' : 's');
    } else {
        uploadBtn.textContent = 'Upload';
    }
    clearBtn.disabled = bulkImagesBusy || bulkImageRows.length === 0;
    input.disabled = bulkImagesBusy;
    overwrite.disabled = bulkImagesBusy;
    picker.classList.toggle('is-busy', bulkImagesBusy);
    bulkImageRows.forEach(updateBulkImageRowUI);
}

function showBulkImagesError(message) {
    const box = document.getElementById('bulkImagesError');
    if (!box) return;
    box.textContent = message;
    box.hidden = false;
}

function hideBulkImagesError() {
    const box = document.getElementById('bulkImagesError');
    if (!box || box.hidden) return;
    box.textContent = '';
    box.hidden = true;
}

function showBulkImagesSummary(message, isError) {
    const box = document.getElementById('bulkImagesSummary');
    if (!box) return;
    box.textContent = message;
    box.className = 'bulk-images-summary' + (isError ? ' is-error' : '');
    box.hidden = false;
}

function hideBulkImagesSummary() {
    const box = document.getElementById('bulkImagesSummary');
    if (!box || box.hidden) return;
    box.textContent = '';
    box.hidden = true;
}

async function uploadBulkImages() {
    if (bulkImagesBusy) return;
    hideBulkImagesError();
    hideBulkImagesSummary();

    const candidates = bulkImageRows.filter(row =>
        row.status === 'ready' || row.status === 'error');
    if (!candidates.length) {
        showBulkImagesError('Choose a matching product for at least one image before uploading.');
        return;
    }

    const csrf = document.getElementById('bulkImagesCsrf').value;
    const overwriteBox = document.getElementById('bulkImagesOverwrite');
    bulkImagesBusy = true;
    document.getElementById('bulkImagesReloadBtn').hidden = true;
    updateBulkImagesControls();

    for (const row of candidates) {
        const target = findBulkImageTarget(row.targetKey);
        if (!target) continue;

        if (target.has_image && !overwriteBox.checked) {
            refreshBulkImageRowState(row);
            updateBulkImageRowUI(row);
            continue;
        }

        row.status = 'uploading';
        row.message = 'Uploading\u2026';
        updateBulkImageRowUI(row);

        try {
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('target_type', target.type);
            body.append('target_id', String(target.id));
            body.append('overwrite', (target.has_image && overwriteBox.checked) ? '1' : '0');
            body.append('image', row.file, row.file.name);

            const response = await fetch('api/upload_product_image.php', {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });

            let data = null;
            try {
                data = await response.json();
            } catch (ignored) {
                data = null;
            }

            if (!response.ok || !data || !data.ok) {
                throw new Error((data && data.error) || ('Upload failed (HTTP ' + response.status + ')'));
            }

            target.has_image = true;
            row.status = 'uploaded';
            row.message = 'Uploaded';
        } catch (error) {
            row.status = 'error';
            row.message = (error && error.message) ? error.message : 'Upload failed';
        }
        updateBulkImageRowUI(row);
    }

    bulkImagesBusy = false;
    updateBulkImagesControls();

    const uploaded = bulkImageRows.filter(row => row.status === 'uploaded').length;
    const failed = bulkImageRows.filter(row => row.status === 'error').length;
    const skipped = bulkImageRows.length - uploaded - failed;
    const parts = [];
    if (uploaded) parts.push('Uploaded ' + uploaded);
    if (skipped) parts.push(skipped + ' skipped');
    if (failed) parts.push(failed + ' failed');
    const message = parts.length ? parts.join(', ') + '.' : 'Nothing was uploaded.';
    showBulkImagesSummary(message + (failed ? ' Fix or retry failed rows.' : ''), failed > 0);
    document.getElementById('bulkImagesReloadBtn').hidden = uploaded === 0;
}

function openBulkImagesModal() {
    resetBulkImages(true);
    openModal('bulkImagesModal');
}
