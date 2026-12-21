/* ==========================================================================
   e-Koperasi - Delivery Dashboard
   Polls api/fetch_deliveries.php every 4 seconds and rebuilds the current
   list only when its data changes. Cards use createElement/textContent so DB
   values are never injected as HTML.
   ========================================================================== */

(function () {
    'use strict';

    const POLL_INTERVAL = 4000;
    const ENDPOINT = 'api/fetch_deliveries.php';
    const list = document.getElementById('deliveryList');

    if (!list) {
        return;
    }

    const CSRF_TOKEN = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const view = list.dataset.view || 'active';
    const outletName = list.dataset.outletName || 'this outlet';
    const bucketName = view === 'active' ? 'mine' : view;
    const countNodes = {
        mine: document.getElementById('myDeliveryCount'),
        available: document.getElementById('availableDeliveryCount'),
        history: document.getElementById('historyDeliveryCount'),
    };

    let lastSignature = null;
    let inFlight = false;

    function makeHiddenInput(name, value) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        return input;
    }

    function makeBadge(text, className) {
        const badgeEl = document.createElement('span');
        badgeEl.className = 'badge ' + className;
        badgeEl.textContent = text;
        return badgeEl;
    }

    function makeItemsList(job) {
        const ul = document.createElement('ul');
        ul.className = 'delivery-items';

        const items = Array.isArray(job.items) ? job.items : [];
        if (items.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'delivery-items-empty';
            empty.textContent = 'No item details available.';
            ul.appendChild(empty);
            return ul;
        }

        items.forEach(item => {
            const li = document.createElement('li');

            const name = document.createElement('span');
            name.className = 'delivery-item-name';
            name.textContent = item.product_name;

            const qty = document.createElement('span');
            qty.className = 'delivery-item-qty';
            qty.textContent = '\u00d7' + item.quantity;

            const price = document.createElement('span');
            price.className = 'delivery-item-price';
            price.textContent = 'RM ' + item.subtotal;

            li.append(name, qty, price);
            ul.appendChild(li);
        });

        return ul;
    }

    function buildActionForm(job) {
        if (view === 'active' && job.delivery_status === 'Assigned') {
            const form = document.createElement('form');
            form.method = 'POST';
            form.append(
                makeHiddenInput('csrf_token', CSRF_TOKEN),
                makeHiddenInput('action', 'start_delivery'),
                makeHiddenInput('delivery_id', job.delivery_id)
            );
            const button = document.createElement('button');
            button.type = 'submit';
            button.className = 'btn-quick';
            button.textContent = 'Start Delivery';
            form.appendChild(button);
            return form;
        }

        if (view === 'active' && job.delivery_status === 'Out_Of_Delivery') {
            const form = document.createElement('form');
            form.method = 'POST';
            form.append(
                makeHiddenInput('csrf_token', CSRF_TOKEN),
                makeHiddenInput('action', 'mark_delivered'),
                makeHiddenInput('delivery_id', job.delivery_id)
            );
            form.addEventListener('submit', function (event) {
                if (!window.confirm('Mark order #' + (job.order_token_label || '---') + ' as delivered?')) {
                    event.preventDefault();
                }
            });
            const button = document.createElement('button');
            button.type = 'submit';
            button.className = 'btn-quick';
            button.textContent = 'Mark Delivered';
            form.appendChild(button);
            return form;
        }

        if (view === 'available') {
            const form = document.createElement('form');
            form.method = 'POST';
            form.append(
                makeHiddenInput('csrf_token', CSRF_TOKEN),
                makeHiddenInput('action', 'claim_delivery'),
                makeHiddenInput('delivery_id', job.delivery_id)
            );
            const button = document.createElement('button');
            button.type = 'submit';
            button.className = 'btn-quick';
            button.textContent = 'Accept Delivery';
            form.appendChild(button);
            return form;
        }

        return null;
    }

    function makeFullCard(job, history) {
        const card = document.createElement('div');
        card.className = 'item-card delivery-card';
        card.dataset.deliveryId = String(job.delivery_id);

        const info = document.createElement('div');
        info.className = 'item-info';

        const heading = document.createElement('h3');
        heading.append('Order #' + (job.order_token_label || '---') + ' \u2014 ' + job.customer_name + ' ');
        heading.appendChild(makeBadge(
            history ? 'Delivered' : (job.delivery_status_label || job.delivery_status),
            history ? 'badge-active' : (
                job.delivery_status === 'Out_Of_Delivery' ? 'badge-low'
                    : (job.delivery_status === 'Pending' ? 'badge-muted' : 'badge-low')
            )
        ));

        info.appendChild(heading);

        if (!history) {
            const phoneLine = document.createElement('p');
            phoneLine.className = 'delivery-line';
            phoneLine.append('Phone: ');
            const phone = document.createElement('strong');
            phone.textContent = job.customer_phone || '-';
            phoneLine.appendChild(phone);
            info.appendChild(phoneLine);
        }

        const detailLine = document.createElement('p');
        detailLine.className = 'delivery-line';
        detailLine.append('Deliver to: ');
        const address = document.createElement('strong');
        address.textContent = job.hostel_block + ', Room ' + job.room_number;
        detailLine.append(address, ' \u2022 Total: ');
        const total = document.createElement('strong');
        total.textContent = 'RM ' + job.total_amount;
        detailLine.append(total);
        if (history && job.date_of_delivery) {
            detailLine.append(' \u2022 Delivered: ' + job.date_of_delivery);
        } else if (!history) {
            detailLine.append(' \u2022 Placed: ' + job.order_date);
        }
        info.appendChild(detailLine);
        info.appendChild(makeItemsList(job));

        card.appendChild(info);

        const action = buildActionForm(job);
        if (action) {
            const actions = document.createElement('div');
            actions.className = 'card-actions';
            actions.appendChild(action);
            card.appendChild(actions);
        }

        return card;
    }

    function makeAvailableCard(job) {
        const card = document.createElement('div');
        card.className = 'item-card delivery-card';
        card.dataset.deliveryId = String(job.delivery_id);

        const info = document.createElement('div');
        info.className = 'item-info';

        const heading = document.createElement('h3');
        heading.append('Order #' + (job.order_token_label || '---') + ' ');
        heading.appendChild(makeBadge('Awaiting assignment', 'badge-muted'));
        info.appendChild(heading);

        const line = document.createElement('p');
        line.className = 'delivery-line';
        line.append('Hostel block: ');
        const block = document.createElement('strong');
        block.textContent = job.hostel_block;
        line.append(block, ' \u2022 Items: ');
        const itemCount = document.createElement('strong');
        itemCount.textContent = String(job.item_count || 0);
        line.append(itemCount, ' \u2022 Total: ');
        const total = document.createElement('strong');
        total.textContent = 'RM ' + job.total_amount;
        line.append(total, ' \u2022 Placed: ' + job.order_date);
        info.appendChild(line);

        const note = document.createElement('p');
        note.className = 'delivery-privacy-note';
        note.textContent = 'Room number, customer details, and item list are shown after you accept this delivery.';
        info.appendChild(note);

        card.appendChild(info);

        const action = buildActionForm(job);
        if (action) {
            const actions = document.createElement('div');
            actions.className = 'card-actions';
            actions.appendChild(action);
            card.appendChild(actions);
        }

        return card;
    }

    function dataSignature(jobs) {
        return jobs.map(job => [
            job.delivery_id,
            job.order_id,
            job.order_token_label,
            job.delivery_status,
            job.order_status || '',
            job.customer_name || '',
            job.customer_phone || '',
            job.hostel_block || '',
            job.room_number || '',
            job.total_amount,
            job.item_count || 0,
            (Array.isArray(job.items) ? job.items : []).map(item =>
                [item.product_name, item.quantity, item.unit_price, item.subtotal].join('\u0003')
            ).join('\u0004')
        ].join('\u0001')).join('\u0002');
    }

    function render(data) {
        const counts = data.counts || {};
        if (countNodes.mine) countNodes.mine.textContent = String(counts.mine != null ? counts.mine : 0);
        if (countNodes.available) countNodes.available.textContent = String(counts.available != null ? counts.available : 0);
        if (countNodes.history) countNodes.history.textContent = String(counts.history != null ? counts.history : 0);

        const jobs = Array.isArray(data[bucketName]) ? data[bucketName] : [];
        const nextSignature = dataSignature(jobs);
        if (nextSignature === lastSignature) {
            return;
        }
        lastSignature = nextSignature;

        if (jobs.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'delivery-empty';
            if (view === 'active') {
                empty.textContent = 'No deliveries assigned to you right now. Check Available for Delivery for ready jobs.';
            } else if (view === 'available') {
                empty.textContent = 'No ready deliveries waiting to be claimed at ' + outletName + '.';
            } else {
                empty.textContent = 'No completed deliveries yet.';
            }
            list.replaceChildren(empty);
            return;
        }

        const fragment = document.createDocumentFragment();
        jobs.forEach(job => {
            fragment.appendChild(
                view === 'available'
                    ? makeAvailableCard(job)
                    : makeFullCard(job, view === 'history')
            );
        });
        list.replaceChildren(fragment);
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
            if (!data || !Array.isArray(data.mine) || !Array.isArray(data.available) || !Array.isArray(data.history)) {
                return;
            }
            render(data);
        } catch (error) {
            // Keep the last rendered list; the next tick retries.
        } finally {
            inFlight = false;
        }
    }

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
