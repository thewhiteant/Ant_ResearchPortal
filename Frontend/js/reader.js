const configNode = document.getElementById('readerConfig');
const config = JSON.parse(configNode.textContent);
const statusNode = document.getElementById('readerStatus');
const pageFrame = document.getElementById('pageFrame');
const canvas = document.getElementById('pdfCanvas');
const overlay = document.getElementById('annotationLayer');
const context = canvas.getContext('2d');
const annotations = [];
let pdfDocument = null;
let pageNumber = 1;
let scale = 1.15;
let fitToWidth = false;
let renderTask = null;
let renderRequest = 0;
let highlightEnabled = false;
let dragStart = null;
let preview = null;
const defaultHighlight = '#ffe36e';

function setStatus(message, isError = false) {
  statusNode.textContent = message;
  statusNode.classList.toggle('error', isError);
}

async function requestAnnotations(method = 'GET', payload = null) {
  const options = { method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
  if (payload) {
    options.headers['Content-Type'] = 'application/json';
    options.headers['X-CSRF-Token'] = config.csrfToken;
    options.body = JSON.stringify({ ...payload, paper_id: config.paperId });
  }
  const response = await fetch(`${config.annotationUrl}?paper_id=${encodeURIComponent(config.paperId)}`, options);
  const result = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(result.error || `Request failed (${response.status}).`);
  return result;
}

function addHighlightNode(annotation) {
  if (Number(annotation.page_number) !== pageNumber) return;
  const mark = document.createElement('span');
  mark.className = 'saved-highlight';
  mark.style.left = `${Number(annotation.x) * 100}%`;
  mark.style.top = `${Number(annotation.y) * 100}%`;
  mark.style.width = `${Number(annotation.width) * 100}%`;
  mark.style.height = `${Number(annotation.height) * 100}%`;
  mark.style.backgroundColor = annotation.color;
  mark.setAttribute('aria-label', annotation.selected_text || 'Private highlight');
  overlay.append(mark);
}

function renderAnnotations() {
  overlay.replaceChildren();
  annotations.filter(item => item.kind === 'highlight').forEach(addHighlightNode);
  document.getElementById('notePageLabel').textContent = String(pageNumber);
  const list = document.getElementById('annotationList');
  list.replaceChildren();
  if (annotations.length === 0) {
    const empty = document.createElement('p');
    empty.className = 'muted';
    empty.textContent = 'No notes or highlights yet. Your work is saved privately.';
    list.append(empty);
    return;
  }
  annotations.forEach(annotation => {
    const item = document.createElement('article');
    item.className = 'annotation-item';
    const top = document.createElement('div');
    top.className = 'annotation-item-top';
    const label = document.createElement('strong');
    label.textContent = `${annotation.kind === 'note' ? 'Note' : 'Highlight'} · page ${annotation.page_number}`;
    const go = document.createElement('button');
    go.type = 'button';
    go.className = 'text-button';
    go.textContent = 'Go to page';
    go.addEventListener('click', () => goToPage(Number(annotation.page_number)));
    top.append(label, go);
    item.append(top);
    if (annotation.kind === 'note') {
      const text = document.createElement('p');
      text.className = 'annotation-content';
      text.textContent = annotation.content;
      item.append(text);
      const controls = document.createElement('div');
      controls.className = 'annotation-actions';
      const edit = document.createElement('button');
      edit.type = 'button';
      edit.className = 'text-button';
      edit.textContent = 'Edit';
      edit.addEventListener('click', () => editNote(item, annotation));
      controls.append(edit);
      item.append(controls);
    } else if (annotation.selected_text) {
      const excerpt = document.createElement('p');
      excerpt.className = 'annotation-content muted';
      excerpt.textContent = annotation.selected_text;
      item.append(excerpt);
    }
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'text-button danger-text';
    remove.textContent = 'Delete';
    remove.addEventListener('click', () => deleteAnnotation(annotation.id));
    if (annotation.kind === 'note') item.querySelector('.annotation-actions').append(remove);
    else item.append(remove);
    list.append(item);
  });
}

function editNote(container, annotation) {
  const editor = document.createElement('form');
  editor.className = 'note-edit-form';
  const textarea = document.createElement('textarea');
  textarea.maxLength = 10000;
  textarea.required = true;
  textarea.value = annotation.content;
  const save = document.createElement('button');
  save.type = 'submit';
  save.className = 'button';
  save.textContent = 'Save';
  const cancel = document.createElement('button');
  cancel.type = 'button';
  cancel.className = 'button';
  cancel.textContent = 'Cancel';
  cancel.addEventListener('click', renderAnnotations);
  editor.append(textarea, save, cancel);
  container.querySelector('.annotation-content').replaceWith(editor);
  editor.addEventListener('submit', async event => {
    event.preventDefault();
    try {
      await requestAnnotations('POST', { operation: 'update', annotation_id: annotation.id, content: textarea.value });
      annotation.content = textarea.value.trim();
      renderAnnotations();
      setStatus('Private note updated.');
    } catch (error) {
      setStatus(error.message, true);
    }
  });
}

async function deleteAnnotation(id) {
  if (!window.confirm('Delete this private annotation?')) return;
  try {
    await requestAnnotations('POST', { operation: 'delete', annotation_id: id });
    const index = annotations.findIndex(item => Number(item.id) === Number(id));
    if (index !== -1) annotations.splice(index, 1);
    renderAnnotations();
    setStatus('Annotation deleted.');
  } catch (error) {
    setStatus(error.message, true);
  }
}

async function saveAnnotation(data) {
  await requestAnnotations('POST', { operation: 'create', ...data });
  const refreshed = await requestAnnotations();
  annotations.splice(0, annotations.length, ...refreshed.annotations);
  renderAnnotations();
  setStatus(data.kind === 'note' ? 'Private note saved.' : 'Private highlight saved.');
}

async function renderPage() {
  if (!pdfDocument) return;
  const requestNumber = ++renderRequest;
  if (renderTask) {
    const previousRender = renderTask;
    renderTask = null;
    try {
      previousRender.cancel();
      await previousRender.promise;
    } catch (error) {
      if (error.name !== 'RenderingCancelledException') throw error;
    }
  }
  const page = await pdfDocument.getPage(pageNumber);
  if (requestNumber !== renderRequest) return;
  const availableWidth = Math.max(320, pageFrame.parentElement.clientWidth - 32);
  const baseViewport = page.getViewport({ scale: 1 });
  const responsiveScale = fitToWidth ? availableWidth / baseViewport.width : Math.min(scale, availableWidth / baseViewport.width);
  const viewport = page.getViewport({ scale: responsiveScale });
  const outputScale = window.devicePixelRatio || 1;
  pageFrame.style.width = `${Math.floor(viewport.width)}px`;
  pageFrame.style.height = `${Math.floor(viewport.height)}px`;
  canvas.width = Math.floor(viewport.width * outputScale);
  canvas.height = Math.floor(viewport.height * outputScale);
  canvas.style.width = `${Math.floor(viewport.width)}px`;
  canvas.style.height = `${Math.floor(viewport.height)}px`;
  renderTask = page.render({
    canvasContext: context,
    viewport,
    transform: outputScale === 1 ? null : [outputScale, 0, 0, outputScale, 0, 0],
  });
  try {
    await renderTask.promise;
    renderTask = null;
  } catch (error) {
    if (error.name !== 'RenderingCancelledException') throw error;
  }
  if (requestNumber !== renderRequest) return;
  document.getElementById('pageNumber').value = String(pageNumber);
  renderAnnotations();
}

async function goToPage(requestedPage) {
  if (!pdfDocument) return;
  pageNumber = Math.max(1, Math.min(pdfDocument.numPages, requestedPage));
  await renderPage();
  setStatus(`Page ${pageNumber} of ${pdfDocument.numPages}.`);
}

function setHighlightMode(enabled) {
  highlightEnabled = enabled;
  document.getElementById('highlightMode').setAttribute('aria-pressed', String(enabled));
  document.getElementById('highlightMode').classList.toggle('active', enabled);
  overlay.classList.toggle('draw-mode', enabled);
  setStatus(enabled ? 'Drag across a page area to save a private highlight.' : 'Highlight drawing is off.');
}

function locationOnPage(event) {
  const bounds = pageFrame.getBoundingClientRect();
  return {
    x: Math.max(0, Math.min(1, (event.clientX - bounds.left) / bounds.width)),
    y: Math.max(0, Math.min(1, (event.clientY - bounds.top) / bounds.height)),
  };
}

overlay.addEventListener('pointerdown', event => {
  if (!highlightEnabled) return;
  event.preventDefault();
  overlay.setPointerCapture(event.pointerId);
  dragStart = locationOnPage(event);
  preview = document.createElement('span');
  preview.className = 'highlight-preview';
  overlay.append(preview);
});

overlay.addEventListener('pointermove', event => {
  if (!dragStart || !preview) return;
  const current = locationOnPage(event);
  preview.style.left = `${Math.min(dragStart.x, current.x) * 100}%`;
  preview.style.top = `${Math.min(dragStart.y, current.y) * 100}%`;
  preview.style.width = `${Math.abs(current.x - dragStart.x) * 100}%`;
  preview.style.height = `${Math.abs(current.y - dragStart.y) * 100}%`;
});

overlay.addEventListener('pointerup', async event => {
  if (!dragStart) return;
  const current = locationOnPage(event);
  const left = Math.min(dragStart.x, current.x);
  const top = Math.min(dragStart.y, current.y);
  const width = Math.abs(current.x - dragStart.x);
  const height = Math.abs(current.y - dragStart.y);
  dragStart = null;
  if (preview) preview.remove();
  preview = null;
  if (width < 0.005 || height < 0.005) {
    setStatus('Highlight area was too small. Drag over the page to try again.', true);
    return;
  }
  try {
    await saveAnnotation({ kind: 'highlight', page_number: pageNumber, x: left, y: top, width, height, color: defaultHighlight });
  } catch (error) {
    setStatus(error.message, true);
  }
});

document.getElementById('noteForm').addEventListener('submit', async event => {
  event.preventDefault();
  const field = document.getElementById('noteText');
  const content = field.value.trim();
  if (!content) return;
  try {
    await saveAnnotation({ kind: 'note', page_number: pageNumber, content, color: defaultHighlight });
    field.value = '';
  } catch (error) {
    setStatus(error.message, true);
  }
});

document.getElementById('previousPage').addEventListener('click', () => goToPage(pageNumber - 1));
document.getElementById('nextPage').addEventListener('click', () => goToPage(pageNumber + 1));
document.getElementById('pageNumber').addEventListener('change', event => goToPage(Number(event.target.value)));
document.getElementById('zoomOut').addEventListener('click', async () => {
  fitToWidth = false;
  scale = Math.max(0.6, scale - 0.15);
  await renderPage();
});
document.getElementById('zoomIn').addEventListener('click', async () => {
  fitToWidth = false;
  scale = Math.min(3, scale + 0.15);
  await renderPage();
});
document.getElementById('fitWidth').addEventListener('click', async () => {
  fitToWidth = true;
  await renderPage();
});
document.getElementById('highlightMode').addEventListener('click', event => {
  setHighlightMode(event.currentTarget.getAttribute('aria-pressed') !== 'true');
});
document.getElementById('highlightPage').addEventListener('click', async () => {
  try {
    await saveAnnotation({ kind: 'highlight', page_number: pageNumber, x: 0, y: 0, width: 1, height: 1, color: defaultHighlight });
  } catch (error) {
    setStatus(error.message, true);
  }
});

document.getElementById('searchForm').addEventListener('submit', async event => {
  event.preventDefault();
  const field = document.getElementById('searchText');
  const term = field.value.trim().toLocaleLowerCase();
  if (!term || !pdfDocument) return;
  setStatus('Searching this paper…');
  try {
    for (let index = 0; index < pdfDocument.numPages; index += 1) {
      const page = await pdfDocument.getPage(index + 1);
      const content = await page.getTextContent();
      const text = content.items.map(item => ('str' in item ? item.str : '')).join(' ').toLocaleLowerCase();
      if (text.includes(term)) {
        await goToPage(index + 1);
        setStatus(`Found “${field.value.trim()}” on page ${index + 1}.`);
        return;
      }
    }
    setStatus('No matching text was found in this paper.', true);
  } catch (error) {
    setStatus(`Search failed: ${error.message}`, true);
  }
});

async function loadPdfLib() {
  if (window.PDFLib) return window.PDFLib;
  await new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = 'https://cdn.jsdelivr.net/npm/pdf-lib@1.17.1/dist/pdf-lib.min.js';
    script.onload = resolve;
    script.onerror = () => reject(new Error('The PDF export library could not be loaded. Check your connection and retry.'));
    document.head.append(script);
  });
  if (!window.PDFLib) throw new Error('The PDF export library did not initialize.');
  return window.PDFLib;
}

async function exportAnnotatedPdf() {
  const button = document.getElementById('exportPdf');
  button.disabled = true;
  setStatus('Preparing your private annotations for export…');
  try {
    const library = await loadPdfLib();
    const response = await fetch(config.streamUrl, { credentials: 'same-origin' });
    if (!response.ok) throw new Error(`The protected PDF could not be loaded (${response.status}).`);
    const documentCopy = await library.PDFDocument.load(await response.arrayBuffer());
    const pages = documentCopy.getPages();
    let noteNumber = 0;
    annotations.forEach(annotation => {
      const target = pages[Number(annotation.page_number) - 1];
      if (!target) return;
      const { width: pageWidth, height: pageHeight } = target.getSize();
      const x = Number(annotation.x || 0.03) * pageWidth;
      const top = Number(annotation.y || 0.03) * pageHeight;
      if (annotation.kind === 'highlight') {
        const boxWidth = Number(annotation.width) * pageWidth;
        const boxHeight = Number(annotation.height) * pageHeight;
        target.drawRectangle({
          x,
          y: pageHeight - top - boxHeight,
          width: boxWidth,
          height: boxHeight,
          color: library.rgb(1, 0.88, 0.34),
          opacity: 0.36,
        });
      } else {
        noteNumber += 1;
        const boxY = pageHeight - top - 18;
        target.drawRectangle({ x, y: boxY, width: 34, height: 18, color: library.rgb(1, 0.9, 0.5), opacity: 0.9 });
        target.drawText(`N${noteNumber}`, { x: x + 5, y: boxY + 5, size: 8, color: library.rgb(0.16, 0.15, 0.12) });
      }
    });
    const notes = annotations.filter(item => item.kind === 'note');
    if (notes.length) {
      const attachment = new TextEncoder().encode(JSON.stringify(notes));
      await documentCopy.attach(attachment, 'private-research-notes.json', {
        mimeType: 'application/json',
        description: 'Private research note content associated with the note markers in this copy.',
      });
    }
    documentCopy.setTitle(`${document.title} — annotated copy`);
    const bytes = await documentCopy.save();
    const url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = `${document.title.replace(/[^\w.-]+/g, '_').slice(0, 100)}-annotated.pdf`;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    setStatus('Annotated copy downloaded. The source PDF remains unchanged.');
  } catch (error) {
    setStatus(error.message || 'Could not export the annotated copy.', true);
  } finally {
    button.disabled = false;
  }
}
document.getElementById('exportPdf').addEventListener('click', exportAnnotatedPdf);

async function startReader() {
  try {
    const pdfjsLib = await import('https://cdn.jsdelivr.net/npm/pdfjs-dist@6.5.438/build/pdf.mjs');
    pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@6.5.438/build/pdf.worker.mjs';
    const loadingTask = pdfjsLib.getDocument({ url: config.streamUrl, withCredentials: true });
    const annotationTask = requestAnnotations();
    [pdfDocument] = await Promise.all([loadingTask.promise]);
    const result = await annotationTask;
    annotations.push(...result.annotations);
    document.getElementById('pageCount').textContent = String(pdfDocument.numPages);
    await renderPage();
    setStatus(`Ready · ${pdfDocument.numPages} pages · your notes are private.`);
  } catch (error) {
    setStatus(`The PDF reader could not load this paper: ${error.message}`, true);
    document.querySelector('.reader-fallback').classList.add('visible');
  }
}

const resizeObserver = new ResizeObserver(() => {
  if (pdfDocument) renderPage().catch(error => setStatus(error.message, true));
});
resizeObserver.observe(document.querySelector('.pdf-stage'));
startReader();
