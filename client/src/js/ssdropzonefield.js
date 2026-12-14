import Dropzone from 'dropzone';

const parseJSON = (value, fallback) => {
  if (!value) {
    return fallback;
  }
  try {
    return JSON.parse(value);
  } catch (e) {
    return fallback;
  }
};

// Upload errors come back as {message: {type, value}} (Silverstripe) or {error} (Dropzone).
const messageText = (message, fallback) => {
  if (typeof message === 'string') {
    return message;
  }
  if (message && message.message && typeof message.message.value === 'string') {
    return message.message.value;
  }
  if (message && typeof message.error === 'string') {
    return message.error;
  }
  return fallback;
};

function initField(holder) {
  const element = holder.querySelector('.dropzone');
  const input = holder.querySelector('input[type="file"][dropzone-config]');
  if (!element || !input || holder.dataset.dropzoneReady) {
    return;
  }
  holder.dataset.dropzoneReady = '1';

  const config = parseJSON(input.getAttribute('dropzone-config'), {});
  // data-schema / data-state: what versions before 1.3 read (only rendered by asset-admin on SS4/5).
  const legacyState = parseJSON(input.getAttribute('data-state'), {});
  const name = input.getAttribute('data-dropzone-name')
    || parseJSON(input.getAttribute('data-schema'), {}).name
    || input.name;
  const existing = parseJSON(input.getAttribute('data-dropzone-files'), null)
    || (legacyState.data && legacyState.data.files)
    || [];
  const inputName = `${name}[Files][]`;
  const removeUrl = config.removeUrl;
  const headers = config.headers || {};
  const single = config.maxFiles === 1;
  delete config.removeUrl;
  if (single) {
    // A new file replaces the current one once it is uploaded, see 'success'. The server still allows only one.
    config.maxFiles = null;
  }

  let container = holder.querySelector('.dropzone-items');
  if (!container) {
    container = document.createElement('div');
    container.className = 'dropzone-items';
    container.hidden = true;
    holder.appendChild(container);
  }

  const hiddenInputs = () => Array.from(holder.querySelectorAll('input[type="hidden"]'))
    .filter((hidden) => hidden.name === inputName);
  const addHiddenInput = (id) => {
    if (hiddenInputs().some((hidden) => hidden.value === String(id))) {
      return;
    }
    const hidden = document.createElement('input');
    hidden.type = 'hidden';
    hidden.name = inputName;
    hidden.value = String(id);
    container.appendChild(hidden);
  };
  const removeHiddenInput = (id) => hiddenInputs()
    .filter((hidden) => hidden.value === String(id))
    .forEach((hidden) => hidden.remove());

  const postRemove = (id) => {
    if (!removeUrl) {
      return;
    }
    const request = new XMLHttpRequest();
    request.open('POST', removeUrl);
    request.setRequestHeader('Content-Type', 'application/json');
    Object.keys(headers).forEach((key) => request.setRequestHeader(key, headers[key]));
    request.send(JSON.stringify({ fileId: id }));
  };

  holder.classList.add('dropzone-field--supported');
  const dropzone = new Dropzone(element, config);

  existing.forEach((file) => {
    if (!file || !file.id) {
      return;
    }
    const mockFile = {
      name: file.name || file.title || '',
      size: file.size || 0,
      accepted: true,
      status: Dropzone.SUCCESS,
      serverId: file.id,
      existing: true,
    };
    dropzone.files.push(mockFile);
    if (file.thumbnail) {
      dropzone.displayExistingFile(mockFile, file.thumbnail);
    } else {
      dropzone.emit('addedfile', mockFile);
      dropzone.emit('complete', mockFile);
    }
    addHiddenInput(file.id);
  });

  dropzone.on('success', (file, response) => {
    const result = Array.isArray(response) ? response[0] : response;
    const id = result && result.id;
    if (!id) {
      return;
    }
    file.serverId = id;
    addHiddenInput(id);

    if (single) {
      dropzone.files
        .filter((other) => other !== file)
        .forEach((other) => {
          other.replaced = true;
          dropzone.removeFile(other);
        });
    }
  });

  dropzone.on('removedfile', (file) => {
    const id = file.serverId;
    if (!id) {
      return;
    }
    removeHiddenInput(id);
    // A replaced existing file is only detached: the form drops it from the record when it is saved.
    if (file.replaced && file.existing) {
      return;
    }
    postRemove(id);
  });

  dropzone.on('error', (file, message) => {
    if (!file.previewElement) {
      return;
    }
    const text = messageText(message, config.dictResponseError || '');
    file.previewElement.querySelectorAll('[data-dz-errormessage]').forEach((node) => {
      node.textContent = text;
    });
  });

  // eslint-disable-next-line no-param-reassign
  holder.dropzone = dropzone;
}

export function init(root = document) {
  root.querySelectorAll('.dropzone-field').forEach(initField);
}

window.SSDropzoneField = { init, Dropzone };

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', () => init());
} else {
  init();
}
