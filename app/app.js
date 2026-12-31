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
    const status = document.querySelector('#copy-status');

    function updateLinks() {
        const value = source.value.replace(/[\p{Cc}\p{Cf}]/gu, '').trim();
        const link = value ? sharing.dataset.url + '?utm_source=' + encodeURIComponent(value.toWellFormed()) : sharing.dataset.url;
        document.querySelector('#share-url').value = link;
        document.querySelector('#share-markdown').value = '![Image](<' + link + '>)';
        const escaped = link.replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
        document.querySelector('#share-html').value = '<img src="' + escaped + '" alt="Image">';
    }

    source.addEventListener('input', updateLinks);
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
    if (!window.confirm('Permanently delete this image and its request history?')) {
        event.preventDefault();
    }
});
