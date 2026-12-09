document.addEventListener('click', (event) => {
    const add = event.target.closest('[data-add-meeting]');
    if (add) {
        const group = add.closest('[data-meetings]');
        const list = group.querySelector('[data-meeting-list]');
        if (list.children.length >= 14) return;
        const index = Number(group.dataset.nextIndex ?? list.children.length);
        const fragment = group.querySelector('template').content.cloneNode(true);
        for (const field of fragment.querySelectorAll('[name]')) {
            field.name = field.name.replace('INDEX', String(index));
        }
        group.dataset.nextIndex = String(index + 1);
        list.append(fragment);
        list.lastElementChild.querySelector('select').focus();
    }

    const remove = event.target.closest('[data-remove-meeting]');
    if (remove) {
        const row = remove.closest('[data-meeting]');
        const list = row.parentElement;
        if (list.children.length > 1) {
            list.closest('[data-meetings]').dataset.nextIndex ??= String(list.children.length);
            row.remove();
        } else {
            for (const field of row.querySelectorAll('select, input')) field.value = '';
        }
    }

    const preview = event.target.closest('[data-preview]');
    if (preview) {
        const form = preview.form;
        if (!form.reportValidity()) return;
        const panel = form.querySelector('[data-preview-panel]');
        const names = form.elements;
        panel.querySelector('[data-summary]').textContent = [
            'Section ' + names.section_number.value,
            names.doctor_id.selectedOptions[0].textContent,
            names.capacity.value + ' seats',
        ].join(' · ');
        const meetings = panel.querySelector('[data-meeting-summary]');
        meetings.replaceChildren();
        for (const row of form.querySelectorAll('[data-meeting]')) {
            const values = Array.from(row.querySelectorAll('select, input'), (field) => field.value);
            const item = document.createElement('li');
            item.textContent = values[0] + ' ' + values[1] + '–' + values[2] + ' · ' + values[3];
            meetings.append(item);
        }
        panel.hidden = false;
        panel.querySelector('button').focus();
    }

    if (event.target.closest('[data-print]')) window.print();
});

for (const item of document.querySelectorAll('[data-copy-item]')) {
    const include = item.querySelector('[data-copy-include]');
    const fields = item.querySelector('[data-copy-fields]');
    const sync = () => { fields.disabled = !include.checked; };
    include.addEventListener('change', sync);
    sync();
}

document.addEventListener('input', (event) => {
    const preview = event.target.closest('[data-section-editor]')?.querySelector('[data-preview-panel]');
    if (preview) preview.hidden = true;
    const copy = event.target.closest('[data-copy-editor]')?.querySelector('[data-copy-confirm]');
    if (copy) copy.hidden = true;
});

document.addEventListener('submit', (event) => {
    const message = event.target.dataset.confirm;
    if (message && !window.confirm(message)) event.preventDefault();
});
