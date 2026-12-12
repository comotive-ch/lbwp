/**
 * Upload, column mapping and import of static mailing lists
 * @author Michael Sebel <michael@comotive.ch>
 */
(function () {
  const config = window.lbwpLmsStaticImport;
  const container = document.getElementById('lms-import');
  if (!config || !container) {
    return;
  }

  const fileInput = container.querySelector('.lms-import__file');
  const readButton = container.querySelector('.lms-import__read');
  const message = container.querySelector('.lms-import__message');
  const mappingContainer = container.querySelector('.lms-import__mapping');
  const text = config.text;

  /**
   * Creates an element with optional class and text content
   * @param {string} tag
   * @param {string} className
   * @param {string} content
   * @returns {HTMLElement}
   */
  function element(tag, className = '', content = '') {
    const node = document.createElement(tag);
    if (className) {
      node.className = className;
    }
    if (content !== '') {
      node.textContent = content;
    }
    return node;
  }

  /**
   * @param {string} content
   * @param {string} type notice type: info, success, error
   */
  function showMessage(content, type = 'info') {
    message.replaceChildren();
    if (content === '') {
      return;
    }
    const notice = element('div', 'notice inline notice-' + type);
    notice.appendChild(element('p', '', content));
    message.appendChild(notice);
  }

  /**
   * @returns {number} the post id, also available on new posts (auto draft)
   */
  function getPostId() {
    return parseInt(document.getElementById('post_ID')?.value || '0', 10);
  }

  /**
   * @param {string} action the ajax action
   * @param {FormData} data
   * @returns {Promise<object>} the json response
   */
  async function post(action, data) {
    data.append('action', action);
    data.append('nonce', config.nonce);
    data.append('postId', getPostId());
    const response = await fetch(window.ajaxurl, {method: 'POST', body: data, credentials: 'same-origin'});
    if (!response.ok) {
      throw new Error(text.genericError);
    }
    const result = await response.json();
    if (!result.success) {
      throw new Error(result.message || text.genericError);
    }
    return result;
  }

  /**
   * Reads the chosen file on the server and renders the mapping step
   */
  async function readFile() {
    if (fileInput.files.length === 0) {
      showMessage(text.chooseFile, 'error');
      return;
    }

    const data = new FormData();
    data.append('file', fileInput.files[0]);
    readButton.disabled = true;
    mappingContainer.replaceChildren();
    showMessage(text.reading);
    try {
      const result = await post('lbwpLmsStaticParse', data);
      showMessage('');
      renderMapping(result);
    } catch (error) {
      showMessage(error.message, 'error');
    } finally {
      readButton.disabled = false;
    }
  }

  /**
   * @param {object} column column info (slug, label, example)
   * @returns {string} option label
   */
  function getColumnLabel(column) {
    let label = column.slug;
    if (column.label !== '' && column.label !== column.slug) {
      label += ' (' + column.label + ')';
    }
    if (column.example !== '') {
      label += ' – ' + text.example + ' ' + column.example;
    }
    return label;
  }

  /**
   * @param {object} result parse response
   * @returns {HTMLSelectElement[]} one select per standard field, keyed by data-field
   */
  function createMappingSelects(result) {
    return Object.entries(config.labels).map(([key]) => {
      const select = element('select', 'lms-import__select');
      select.dataset.field = key;
      select.appendChild(new Option(text.noMapping, ''));
      result.columns.forEach((column, index) => {
        const selected = result.mapping[key] === index;
        select.appendChild(new Option(getColumnLabel(column), String(index), selected, selected));
      });
      return select;
    });
  }

  /**
   * @param {object} result parse response
   * @param {HTMLSelectElement[]} selects
   * @returns {HTMLTableElement} preview table with mapped columns highlighted
   */
  function createPreview(result, selects) {
    const table = element('table', 'mbh-generic-table lms-import__preview');
    const head = element('tr');
    result.columns.forEach(column => head.appendChild(element('th', '', column.slug)));
    table.appendChild(head);
    result.preview.forEach(row => {
      const tr = element('tr');
      row.forEach(cell => tr.appendChild(element('td', '', cell)));
      table.appendChild(tr);
    });

    const highlight = () => {
      const mapped = {};
      selects.forEach(select => {
        if (select.value !== '') {
          mapped[select.value] = config.labels[select.dataset.field];
        }
      });
      head.querySelectorAll('th').forEach((th, index) => {
        th.classList.toggle('is-mapped', mapped[index] !== undefined);
        th.title = mapped[index] || '';
      });
    };
    selects.forEach(select => select.addEventListener('change', highlight));
    highlight();
    return table;
  }

  /**
   * @param {object} result parse response
   */
  function renderMapping(result) {
    const summary = text.summary
      .replace('%rows%', result.rowCount)
      .replace('%columns%', result.columns.length)
      .replace('%file%', result.fileName);
    mappingContainer.appendChild(element('p', 'lms-import__summary', summary));
    if (!result.hasHeader) {
      mappingContainer.appendChild(element('p', 'description', text.noHeader));
    }

    mappingContainer.appendChild(element('h4', '', text.mapping));
    mappingContainer.appendChild(element('p', 'description', text.mappingHelp));
    const selects = createMappingSelects(result);
    const fields = element('table', 'form-table lms-import__fields');
    selects.forEach(select => {
      const key = select.dataset.field;
      const row = element('tr');
      const label = element('th', '', config.labels[key] + (key === 'email' ? ' *' : ''));
      const cell = element('td');
      cell.appendChild(select);
      row.append(label, cell);
      fields.appendChild(row);
    });

    const importType = element('select', 'lms-import__type');
    Object.entries(config.importTypes).forEach(([value, label]) => {
      importType.appendChild(new Option(label, value, value === result.importType, value === result.importType));
    });
    const typeRow = element('tr');
    const typeCell = element('td');
    typeCell.appendChild(importType);
    typeRow.append(element('th', '', text.importType), typeCell);
    fields.appendChild(typeRow);
    mappingContainer.appendChild(fields);

    mappingContainer.appendChild(element('h4', '', text.preview));
    const previewWrap = element('div', 'lms-import__preview-wrap');
    previewWrap.appendChild(createPreview(result, selects));
    mappingContainer.appendChild(previewWrap);

    const actions = element('p', 'lms-import__actions');
    const start = element('button', 'button button-primary', text.start);
    const cancel = element('button', 'button', text.cancel);
    start.type = cancel.type = 'button';
    start.addEventListener('click', () => runImport(result.token, selects, importType, start));
    cancel.addEventListener('click', () => {
      mappingContainer.replaceChildren();
      fileInput.value = '';
      showMessage('');
    });
    actions.append(start, cancel);
    mappingContainer.appendChild(actions);
  }

  /**
   * @param {HTMLSelectElement[]} selects
   * @returns {string} validation error or empty string
   */
  function validateMapping(selects) {
    const values = selects.map(select => select.value).filter(value => value !== '');
    if (selects.find(select => select.dataset.field === 'email').value === '') {
      return text.emailRequired;
    }
    if (new Set(values).size !== values.length) {
      return text.duplicateColumn;
    }
    return '';
  }

  /**
   * @param {string} token the cached upload token
   * @param {HTMLSelectElement[]} selects
   * @param {HTMLSelectElement} importType
   * @param {HTMLButtonElement} button
   */
  async function runImport(token, selects, importType, button) {
    const error = validateMapping(selects);
    if (error !== '') {
      showMessage(error, 'error');
      return;
    }

    const data = new FormData();
    data.append('token', token);
    data.append('importType', importType.value);
    data.append('title', document.getElementById('title')?.value || '');
    selects.forEach(select => data.append('mapping[' + select.dataset.field + ']', select.value));
    button.disabled = true;
    showMessage(text.importing);
    try {
      const result = await post('lbwpLmsStaticImport', data);
      showMessage(result.message, 'success');
      window.onbeforeunload = null;
      window.location.href = result.redirect;
    } catch (exception) {
      showMessage(exception.message, 'error');
      button.disabled = false;
    }
  }

  readButton.addEventListener('click', readFile);
})();
