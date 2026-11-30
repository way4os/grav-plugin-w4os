// The address of a page for people (a field web-address, its way chosen): the whole address it gives under the field, as it is
// chosen; the pages of the site chosen by typing a part of their name, each shown with its address (two pages may have one name).
// The same for a field of a page of the site (select[data-w4os-searchable]).
document.querySelectorAll('select[data-w4os-searchable]').forEach((select) => {
    if (typeof TomSelect === 'undefined' || select.tomselect) {
        return;
    }
    new TomSelect(select, {
        maxOptions: null,
        allowEmptyOption: true,
        searchField: ['text', 'value'],
        render: {
            option: (data, escape) => (data.value === '' ? '<div>&nbsp;</div>'
                : `<div><div>${escape(data.text)}</div><div class="small text-secondary">${escape(data.value)}</div></div>`),
            item: (data, escape) => `<div>${escape(data.text)}</div>`,
        },
    });
});

document.querySelectorAll('fieldset.w4os-web-address').forEach((fieldset) => {
    const way = () => fieldset.querySelector('input[type=radio][name$="[way]"]:checked')?.value || '';
    const page = fieldset.querySelector('select[name$="[page]"]');
    const path = fieldset.querySelector('input[name$="[path]"]');
    const url = fieldset.querySelector('input[name$="[url]"]');
    // Between its inputs and its description (the template puts it there), else after its inputs
    let shown = fieldset.querySelector('.w4os-final-url');
    if (!shown) {
        shown = document.createElement('div');
        shown.className = 'form-text w4os-final-url';
        fieldset.appendChild(shown);
    }
    const update = () => {
        let address = '';
        if (way() === 'helpers' && path) {
            const base = path.dataset.w4osBase || '';
            address = base === '' ? '' : base.replace(/\/+$/, '') + '/' + (path.value.trim() || path.dataset.w4osDefault || '').replace(/^\/+/, '');
        } else if (way() === 'page' && page) {
            address = page.value;
        } else if (way() === 'url' && url) {
            address = url.value.trim();
        }
        shown.textContent = address;
        shown.hidden = address === '';
    };
    fieldset.addEventListener('change', update);
    fieldset.addEventListener('input', update);
    // Until it is changed, the address the page was given (none for one not set: the way pre-selected is no address); an
    // older page without it, the one of its way
    shown.dataset.w4osGiven === undefined && update();
});
