'use strict';

const passkey = document.querySelector('#passkey');
passkey?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = passkey.querySelector('button');
    const status = document.querySelector('#passkey-status');
    const token = document.querySelector('#token');
    button.disabled = true;
    status.textContent = 'Waiting for your passkey…';

    async function ceremony(body) {
        const response = await fetch(passkey.dataset.endpoint, {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'X-CSRF-Token': passkey.dataset.csrf},
            body: JSON.stringify(body),
        });
        if (!response.ok) {
            throw new Error('Passkey verification failed.');
        }
        return response.json();
    }

    try {
        if (!window.PublicKeyCredential?.parseCreationOptionsFromJSON
            || !window.PublicKeyCredential?.parseRequestOptionsFromJSON
            || !window.PublicKeyCredential?.prototype.toJSON) {
            status.textContent = 'Use a current browser with passkey support over HTTPS.';
            return;
        }
        const options = await ceremony({step: 'begin', token: token?.value});
        const credential = token
            ? await navigator.credentials.create({publicKey: PublicKeyCredential.parseCreationOptionsFromJSON(options)})
            : await navigator.credentials.get({publicKey: PublicKeyCredential.parseRequestOptionsFromJSON(options)});
        await ceremony({step: 'finish', credential: credential.toJSON()});
        window.location.assign(passkey.dataset.endpoint.replace(/\/passkey$/, ''));
    } catch (error) {
        status.textContent = error.name === 'NotAllowedError'
            ? 'The passkey prompt was canceled or timed out.'
            : 'Could not complete passkey verification. Check your passkey or setup token and try again.';
    } finally {
        button.disabled = false;
        if (token) {
            token.value = '';
        }
    }
});

const sharing = document.querySelector('#sharing');
if (sharing) {
    const source = document.querySelector('#share-source');
    const domain = document.querySelector('#share-domain');
    const status = document.querySelector('#copy-status');

    function updateLinks() {
        const value = source.value;
        const base = domain ? domain.value + new URL(sharing.dataset.url).pathname : sharing.dataset.url;
        const link = value ? base + '?utm_source=' + encodeURIComponent(value) : base;
        document.querySelector('#share-url').value = link;
        document.querySelector('#share-markdown').value = '![Image](<' + link + '>)';
        const escaped = link.replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
        document.querySelector('#share-html').value = '<img src="' + escaped + '" alt="Image">';
    }

    source.addEventListener('change', updateLinks);
    domain?.addEventListener('change', updateLinks);
    updateLinks();
    sharing.querySelectorAll('[data-copy]').forEach((button) => {
        button.addEventListener('click', async () => {
            const input = document.getElementById(button.dataset.copy);
            try {
                await navigator.clipboard.writeText(input.value);
                status.textContent = 'Copied.';
            } catch {
                input.select();
                status.textContent = 'Copy the selected text.';
            }
        });
    });
}

document.querySelector('[data-delete]')?.addEventListener('submit', (event) => {
    if (!window.confirm('Permanently delete this image and its visitor associations?')) {
        event.preventDefault();
    }
});

const screenshotButton = document.querySelector('#take-screenshot');
if (screenshotButton) {
    const fileInput = document.querySelector('#image');
    const cropFile = document.querySelector('#crop-file');
    const dialog = document.querySelector('#crop-dialog');
    const source = document.querySelector('#crop-source');
    const preview = document.querySelector('#crop-preview');
    const status = document.querySelector('#crop-status');
    const error = document.querySelector('#crop-error');
    const confirm = document.querySelector('#confirm-crop');
    const retake = document.querySelector('#retake-screenshot');
    const fields = ['x', 'y', 'w', 'h'].map(key => document.querySelector('#crop-' + key));
    const supported = window.isSecureContext && typeof navigator.mediaDevices?.getDisplayMedia === 'function';
    let original;
    let drag;
    let generation = 0;
    let trigger;
    let busy = false;
    let stream;
    let pendingFrame;
    let inputVersion = 0;
    let validating = false;
    const dropZone = document.querySelector('#image-drop-zone');
    const pasteButton = document.querySelector('#paste-image');
    const pending = document.querySelector('#pending-image');
    const thumbnail = document.querySelector('#pending-preview');
    const pendingName = document.querySelector('#pending-name');

    function clearCrop() {
        ++generation;
        if (original) {
            original.width = original.height = 1;
            original = null;
        }
        source.width = source.height = preview.width = preview.height = 1;
        drag = null;
        error.textContent = '';
    }

    function dismiss() {
        clearCrop();
        if (dialog.open) dialog.close();
        trigger?.focus();
    }

    function raster(width, height) {
        if (!width || !height || width > 16384 || height > 16384 || width * height > 40_000_000) {
            throw new Error('This source is too large to crop in the browser. Pick a smaller display, window or file.');
        }
        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        return canvas;
    }

    function selection() {
        const [x, y, w, h] = fields.map(field => field.valueAsNumber);
        return [x, y, w, h].every(Number.isInteger) && x >= 0 && y >= 0 && w > 0 && h > 0
            && x + w <= original.width && y + h <= original.height ? [x, y, w, h] : null;
    }

    function render() {
        if (!original) return;
        const crop = selection();
        const context = source.getContext('2d');
        context.drawImage(original, 0, 0);
        preview.width = preview.height = 1;
        confirm.disabled = true;
        if (!crop) {
            error.textContent = 'Enter a crop inside the source image.';
            return;
        }
        const [x, y, w, h] = crop;
        context.fillStyle = 'rgba(13, 20, 31, .58)';
        context.fillRect(0, 0, original.width, y);
        context.fillRect(0, y, x, h);
        context.fillRect(x + w, y, original.width - x - w, h);
        context.fillRect(0, y + h, original.width, original.height - y - h);
        const size = document.querySelector('#crop-size');
        size.textContent = w + ' × ' + h + ' source pixels';
        if (w > 6000 || h > 6000 || w * h > 12_000_000) {
            error.textContent = 'Select up to 6,000 pixels per side and 12 megapixels.';
            return;
        }
        error.textContent = '';
        preview.width = w;
        preview.height = h;
        preview.getContext('2d').drawImage(original, x, y, w, h, 0, 0, w, h);
        confirm.disabled = false;
    }

    function openCrop(canvas, screenshot) {
        clearCrop();
        original = canvas;
        source.width = canvas.width;
        source.height = canvas.height;
        fields.forEach((field, index) => {
            field.min = index < 2 ? 0 : 1;
            field.max = index % 2 === 0 ? canvas.width : canvas.height;
            field.value = [0, 0, canvas.width, canvas.height][index];
        });
        retake.hidden = !screenshot;
        dialog.showModal();
        render();
    }

    async function takeScreenshot() {
        if (!supported || busy || validating) return;
        busy = true;
        dismiss();
        trigger = screenshotButton;
        status.textContent = 'Choose a screen, window or tab in your browser.';
        const captureGeneration = generation;
        const video = document.createElement('video');
        video.muted = true;
        video.playsInline = true;
        let captured;
        let timer;
        try {
            stream = await navigator.mediaDevices.getDisplayMedia({video: true, audio: false});
            if (captureGeneration !== generation) return;
            const frame = new Promise((resolve, reject) => {
                pendingFrame = reject;
                timer = setTimeout(() => reject(new Error('The shared display did not produce a frame.')), 10000);
                for (const track of stream.getVideoTracks()) {
                    track.addEventListener('ended', () => reject(new Error('Screen sharing ended before capture.')), {once: true});
                }
                video.addEventListener('loadeddata', resolve, {once: true});
                video.addEventListener('error', () => reject(new Error('The display frame could not be read.')), {once: true});
            });
            video.srcObject = stream;
            await Promise.all([video.play(), frame]);
            captured = raster(video.videoWidth, video.videoHeight);
            captured.getContext('2d').drawImage(video, 0, 0);
        } catch (failure) {
            status.textContent = failure.name === 'NotAllowedError'
                ? 'Screen sharing was canceled or denied. You can upload a screenshot file instead.'
                : (failure.message || 'Capture failed.') + ' You can upload a screenshot file instead.';
        } finally {
            clearTimeout(timer);
            pendingFrame = null;
            stream?.getTracks().forEach(track => track.stop());
            stream = null;
            video.srcObject = null;
            busy = false;
        }
        if (captured) {
            status.textContent = 'Screen sharing stopped. Review the crop before uploading.';
            openCrop(captured, true);
        }
    }

    screenshotButton.addEventListener('click', takeScreenshot);
    retake.addEventListener('click', takeScreenshot);
    screenshotButton.disabled = !supported;
    if (!supported) status.textContent = 'Screen capture is unavailable in this browser. You can upload and crop a screenshot file.';

    function clearPending() {
        thumbnail.width = thumbnail.height = 1;
        pendingName.textContent = '';
        pending.hidden = true;
        cropFile.disabled = true;
    }

    async function acceptFile(file, fromPicker = false) {
        if (!file || busy || dialog.open) return;
        const ticket = ++inputVersion;
        validating = true;
        if (fromPicker) clearPending();
        let bitmap;
        try {
            if (file.size < 1 || file.size > 5 * 1024 * 1024) {
                throw new Error('Choose one image up to 5 MiB.');
            }
            const header = new Uint8Array(await file.slice(0, 12).arrayBuffer());
            const ascii = String.fromCharCode(...header);
            const mime = header[0] === 255 && header[1] === 216 && header[2] === 255 ? 'image/jpeg'
                : ascii.startsWith('\x89PNG\r\n\x1a\n') ? 'image/png'
                : ascii.startsWith('RIFF') && ascii.slice(8) === 'WEBP' ? 'image/webp' : '';
            if (!mime) throw new Error('Choose a JPEG, PNG or WebP image.');
            bitmap = await createImageBitmap(file);
            if (ticket !== inputVersion) return;
            if (bitmap.width > 16384 || bitmap.height > 16384 || bitmap.width * bitmap.height > 40_000_000) {
                throw new Error('This image is too large to process in the browser.');
            }
            if (!fromPicker) {
                const transfer = new DataTransfer();
                transfer.items.add(new File([file], file.name, {type: mime}));
                fileInput.files = transfer.files;
            }
            const ratio = Math.min(1, 112 / bitmap.width, 76 / bitmap.height);
            thumbnail.width = Math.max(1, Math.round(bitmap.width * ratio));
            thumbnail.height = Math.max(1, Math.round(bitmap.height * ratio));
            thumbnail.getContext('2d').drawImage(bitmap, 0, 0, thumbnail.width, thumbnail.height);
            pendingName.textContent = file.name;
            pending.hidden = false;
            cropFile.disabled = false;
            status.textContent = bitmap.width > 6000 || bitmap.height > 6000 || bitmap.width * bitmap.height > 12_000_000
                ? 'Crop this image to 6,000 pixels per side and 12 megapixels before uploading.'
                : 'Image ready. Crop it or select Upload.';
            fileInput.setCustomValidity(bitmap.width > 6000 || bitmap.height > 6000 || bitmap.width * bitmap.height > 12_000_000
                ? 'Crop this image before uploading.' : '');
        } catch (failure) {
            if (ticket !== inputVersion) return;
            if (fromPicker) fileInput.value = '';
            status.textContent = failure.message || 'Could not read this image.';
        } finally {
            bitmap?.close();
            if (ticket === inputVersion) validating = false;
        }
    }

    function acceptFiles(files) {
        if (files.length !== 1) {
            status.textContent = files.length ? 'Choose one image at a time.' : 'No image file found. Drop or paste an actual image.';
            return;
        }
        void acceptFile(files[0]);
    }

    fileInput.addEventListener('change', () => {
        fileInput.setCustomValidity('');
        if (fileInput.files.length) void acceptFile(fileInput.files[0], true);
        else clearPending();
    });
    fileInput.form.addEventListener('submit', event => {
        if (validating || busy || dialog.open) {
            event.preventDefault();
            status.textContent = 'Wait for the image to finish preparing.';
        }
    });
    document.querySelector('#remove-image').addEventListener('click', () => {
        ++inputVersion;
        validating = false;
        fileInput.value = '';
        fileInput.setCustomValidity('');
        clearPending();
        status.textContent = 'Image removed.';
        fileInput.focus();
    });
    dropZone.addEventListener('dragover', event => {
        event.preventDefault();
        dropZone.classList.add('is-dragging');
        if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
    });
    dropZone.addEventListener('dragleave', event => {
        if (!dropZone.contains(event.relatedTarget)) dropZone.classList.remove('is-dragging');
    });
    dropZone.addEventListener('drop', event => {
        event.preventDefault();
        dropZone.classList.remove('is-dragging');
        acceptFiles(Array.from(event.dataTransfer?.files ?? []));
    });
    document.addEventListener('paste', event => {
        if (event.defaultPrevented || dialog.open || event.target.closest?.('input:not([type="file"]), textarea, select, [role="textbox"]')
            || event.target.isContentEditable) return;
        const files = Array.from(event.clipboardData?.files ?? []);
        if (!files.length) return;
        event.preventDefault();
        acceptFiles(files);
    });
    pasteButton.hidden = !window.isSecureContext || typeof navigator.clipboard?.read !== 'function';
    pasteButton.addEventListener('click', async () => {
        if (busy || dialog.open || validating) return;
        const ticket = inputVersion;
        pasteButton.disabled = true;
        try {
            const items = await navigator.clipboard.read();
            if (ticket !== inputVersion || busy || dialog.open) return;
            const images = items.flatMap(item => {
                const type = ['image/png', 'image/jpeg', 'image/webp'].find(format => item.types.includes(format));
                return type ? [[item, type]] : [];
            });
            if (images.length !== 1) {
                status.textContent = images.length ? 'Paste one image at a time.' : 'No supported image found on the clipboard.';
                return;
            }
            const [item, type] = images[0];
            const blob = await item.getType(type);
            if (ticket !== inputVersion || busy || dialog.open) return;
            acceptFiles([new File([blob], 'clipboard.' + type.split('/')[1], {type})]);
        } catch {
            if (ticket === inputVersion) status.textContent = 'Clipboard access was denied or unavailable. Try Ctrl+V or Cmd+V, or choose a file.';
        } finally {
            pasteButton.disabled = false;
        }
    });

    cropFile.addEventListener('click', async () => {
        if (busy || validating || !fileInput.files.length) return;
        busy = true;
        trigger = cropFile;
        const file = fileInput.files[0];
        let bitmap;
        try {
            bitmap = await createImageBitmap(file);
            if (fileInput.files[0] !== file) return;
            const canvas = raster(bitmap.width, bitmap.height);
            canvas.getContext('2d').drawImage(bitmap, 0, 0);
            openCrop(canvas, false);
        } catch (failure) {
            status.textContent = failure.message || 'Could not open this file for cropping.';
        } finally {
            bitmap?.close();
            busy = false;
        }
    });

    function point(event) {
        const bounds = source.getBoundingClientRect();
        return [
            Math.max(0, Math.min(source.width, (event.clientX - bounds.left) * source.width / bounds.width)),
            Math.max(0, Math.min(source.height, (event.clientY - bounds.top) * source.height / bounds.height)),
        ];
    }
    source.addEventListener('pointerdown', event => {
        if (event.button !== 0 || !event.isPrimary) return;
        drag = point(event);
        source.setPointerCapture(event.pointerId);
    });
    function moveSelection(event) {
        if (!drag || !event.isPrimary) return;
        const [x, y] = point(event);
        const left = Math.min(source.width - 1, Math.floor(Math.min(x, drag[0])));
        const top = Math.min(source.height - 1, Math.floor(Math.min(y, drag[1])));
        const values = [left, top, Math.max(1, Math.ceil(Math.max(x, drag[0])) - left),
            Math.max(1, Math.ceil(Math.max(y, drag[1])) - top)];
        fields.forEach((field, index) => { field.value = values[index]; });
        render();
    }
    source.addEventListener('pointermove', moveSelection);
    source.addEventListener('pointerup', event => { moveSelection(event); drag = null; });
    source.addEventListener('lostpointercapture', () => { drag = null; });
    fields.forEach(field => field.addEventListener('input', render));
    document.querySelector('#cancel-crop').addEventListener('click', dismiss);
    dialog.addEventListener('cancel', event => { event.preventDefault(); dismiss(); });
    window.addEventListener('pagehide', event => {
        ++inputVersion;
        validating = false;
        if (event.persisted) {
            fileInput.value = '';
            fileInput.setCustomValidity('');
            clearPending();
        }
        stream?.getTracks().forEach(track => track.stop());
        pendingFrame?.(new Error('Capture canceled.'));
        dismiss();
    });

    confirm.addEventListener('click', async () => {
        const crop = original && selection();
        if (!crop) return;
        const marker = generation;
        const [x, y, w, h] = crop;
        const output = raster(w, h);
        confirm.disabled = true;
        try {
            const pixels = original.getContext('2d').getImageData(x, y, w, h);
            for (let index = 0; index < pixels.data.length; index += 4) {
                if (pixels.data[index + 3] === 0) {
                    pixels.data[index] = pixels.data[index + 1] = pixels.data[index + 2] = 0;
                }
            }
            output.getContext('2d').putImageData(pixels, 0, 0);
            const blob = await new Promise(resolve => output.toBlob(resolve, 'image/png'));
            if (marker !== generation) return;
            if (!blob || blob.size > 5 * 1024 * 1024) {
                error.textContent = 'The cropped PNG exceeds 5 MiB or could not be encoded. Select a smaller area.';
                return;
            }
            const bytes = await blob.arrayBuffer();
            if (marker !== generation) return;
            const data = new DataView(bytes);
            const parts = [bytes.slice(0, 8)];
            let complete = false;
            for (let at = 8; at + 12 <= bytes.byteLength;) {
                const length = data.getUint32(at);
                const type = data.getUint32(at + 4);
                const end = at + length + 12;
                if (end > bytes.byteLength) break;
                if ([0x49484452, 0x49444154, 0x49454e44].includes(type)) parts.push(bytes.slice(at, end));
                else if (!(data.getUint8(at + 4) & 32)) throw new Error('Unexpected critical PNG chunk.');
                if (type === 0x49454e44) {
                    complete = length === 0 && end === bytes.byteLength;
                    break;
                }
                at = end;
            }
            if (!complete) throw new Error('Could not validate the cropped PNG.');
            const transfer = new DataTransfer();
            transfer.items.add(new File(parts, 'cropped-image.png', {type: 'image/png'}));
            fileInput.files = transfer.files;
            fileInput.setCustomValidity('');
            pendingName.textContent = 'cropped-image.png';
            pending.hidden = false;
            const ratio = Math.min(1, 112 / w, 76 / h);
            thumbnail.width = Math.max(1, Math.round(w * ratio));
            thumbnail.height = Math.max(1, Math.round(h * ratio));
            thumbnail.getContext('2d').drawImage(output, 0, 0, thumbnail.width, thumbnail.height);
            cropFile.disabled = false;
            status.textContent = 'Crop ready. Select Upload to send only the cropped PNG.';
            dismiss();
        } catch {
            if (marker === generation) error.textContent = 'Could not prepare the crop. Try again.';
        } finally {
            output.width = output.height = 1;
            if (marker === generation) confirm.disabled = false;
        }
    });
}
