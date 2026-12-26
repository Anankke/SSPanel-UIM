(function () {
    'use strict';

    const byId = (id) => document.getElementById(id);
    const targetOf = (toggle) => byId((toggle.dataset.target || toggle.getAttribute('href')).slice(1));

    const toggles = {
        menu(toggle) {
            targetOf(toggle).classList.add('in');
        },
        dropdown(toggle) {
            toggle.parentElement.classList.toggle('open');
        },
        collapse(toggle) {
            toggle.setAttribute('aria-expanded', targetOf(toggle).classList.toggle('in'));
        },
        tab(toggle) {
            const pane = targetOf(toggle);
            const item = toggle.closest('li');

            for (const sibling of item.parentElement.children) {
                sibling.classList.toggle('active', sibling === item);
            }

            for (const sibling of pane.parentElement.children) {
                sibling.classList.toggle('active', sibling === pane);
                sibling.classList.toggle('in', sibling === pane);
            }
        },
        modal(toggle) {
            targetOf(toggle).showModal();
        }
    };

    function closeOpen(event) {
        for (const dropdown of document.querySelectorAll('.dropdown.open')) {
            if (!dropdown.firstElementChild.contains(event.target)) {
                dropdown.classList.remove('open');
            }
        }

        if (event.target.matches('.menu') || event.key === 'Escape') {
            document.querySelector('.menu.in')?.classList.remove('in');
        }
    }

    document.addEventListener('click', function (event) {
        closeOpen(event);

        if (event.target.matches('dialog:not([data-static])') || event.target.closest('[data-dismiss="modal"]')) {
            event.target.closest('dialog').close();
            return;
        }

        const toggle = event.target.closest('[data-toggle]');

        if (toggle) {
            event.preventDefault();
            toggles[toggle.dataset.toggle](toggle);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeOpen(event);
        }
    });

    const header = document.querySelector('.header-waterfall');

    if (header) {
        document.addEventListener('scroll', () => header.classList.toggle('affix', window.scrollY > 0), { passive: true });
    }

    function floatLabel(control) {
        control.closest('.form-group-label')?.classList.toggle(
            'control-highlight',
            control.value !== '' || control.matches('select, [type^="date"]')
        );
    }

    document.querySelectorAll('.form-group-label .form-control').forEach(floatLabel);
    document.addEventListener('input', (event) => floatLabel(event.target));
    document.addEventListener('change', (event) => floatLabel(event.target));

    window.showResult = function (success, message) {
        const type = success ? 'success' : 'fail';

        byId(type + '-message').textContent = message;
        byId(type + '-dialog').showModal();
    };

    window.confirmNotice = function (message, onConfirm) {
        byId('notice-message').textContent = message;
        byId('notice-confirm').onclick = onConfirm;
        byId('notice-dialog').showModal();
    };

    htmx.on('htmx:confirm', function (event) {
        if (event.detail.question) {
            event.preventDefault();
            window.confirmNotice(event.detail.question, () => event.detail.issueRequest(true));
        }
    });

    document.addEventListener('click', async function (event) {
        const text = event.target.closest('.copy')?.dataset.clipboardText;

        if (text === undefined) {
            return;
        }

        try {
            await navigator.clipboard.writeText(text);
            window.showResult(true, '已复制，请您继续接下来的操作');
        } catch (error) {
            window.prompt('复制失败，请手动复制以下内容：', text);
        }
    });

    // [data-views="key"] holds [data-view="name"] buttons and [data-view-pane="name"] panes; the choice is remembered per key.
    document.querySelectorAll('[data-views]').forEach(function (root) {
        const buttons = [...root.querySelectorAll('[data-view]')];
        const storageKey = 'material-view-' + root.dataset.views;

        function show(name) {
            root.querySelectorAll('[data-view-pane]').forEach((pane) => {
                pane.hidden = pane.dataset.viewPane !== name;
            });
            buttons.forEach((button) => button.setAttribute('aria-pressed', button.dataset.view === name));
        }

        buttons.forEach((button) => button.addEventListener('click', function () {
            localStorage.setItem(storageKey, button.dataset.view);
            show(button.dataset.view);
        }));

        const saved = localStorage.getItem(storageKey);

        show(buttons.some((button) => button.dataset.view === saved) ? saved : buttons[0].dataset.view);
    });

    window.drawBarChart = function (element, labels, values, unit) {
        const max = Math.max(0, ...values);

        element.className = 'bar-chart';
        element.replaceChildren(...values.map(function (value, i) {
            const column = document.createElement('div');
            const bar = document.createElement('div');
            const label = document.createElement('span');

            column.title = labels[i] + '：' + value + ' ' + unit;
            bar.className = 'bar-chart-bar';
            bar.dataset.value = value;
            bar.style.height = (max === 0 ? 0 : value / max * 100) + '%';
            label.textContent = labels[i];
            column.append(bar, label);

            return column;
        }));
    };
})();
