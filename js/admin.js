(function () {
    'use strict';

    const root = document.getElementById('federatedstream-admin');
    const form = document.getElementById('federatedstream-form');
    if (!root || !form) return;

    const result = document.getElementById('federatedstream-result');
    const filter = document.getElementById('federatedstream-document-filter');
    const filterOptions = document.getElementById('federatedstream-document-options');
    const saveUrl = root.dataset.saveUrl;
    const resetUrl = root.dataset.resetUrl;

    function setMessage(message, isError) {
        result.textContent = message;
        result.classList.toggle('error', Boolean(isError));
    }

    function updateDocumentOptions() {
        filterOptions.hidden = !filter.checked;
    }

    async function post(url, payload) {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                requesttoken: OC.requestToken,
            },
            body: JSON.stringify(payload || {}),
        });
        const body = await response.json();
        if (!response.ok) throw new Error(body.message || 'The request could not be completed.');
        return body;
    }

    filter.addEventListener('change', updateDocumentOptions);
    updateDocumentOptions();

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        const data = new FormData(form);
        const submit = form.querySelector('button[type="submit"]');
        submit.disabled = true;
        try {
            const response = await post(saveUrl, {
                streamingEnabled: data.get('streamingEnabled') === '1',
                uploadStreamingEnabled: data.get('uploadStreamingEnabled') === '1',
                excludedExtensions: data.get('excludedExtensions') || '',
                documentFilterEnabled: data.get('documentFilterEnabled') === '1',
                bufferMiB: Number(data.get('bufferMiB')),
                connectTimeout: Number(data.get('connectTimeout')),
                readTimeout: Number(data.get('readTimeout')),
                uploadIdleTimeout: Number(data.get('uploadIdleTimeout')),
                diagnosticsEnabled: data.get('diagnosticsEnabled') === '1',
                federatedFolderDownloadProtectionEnabled: data.get('federatedFolderDownloadProtectionEnabled') === '1',
                federatedFolderDownloadLimitMiB: Number(data.get('federatedFolderDownloadLimitMiB')),
            });
            setMessage(response.message, false);
        } catch (error) {
            setMessage(error.message, true);
        } finally {
            submit.disabled = false;
        }
    });

    document.getElementById('federatedstream-reset').addEventListener('click', async function () {
        const button = document.getElementById('federatedstream-reset');
        button.disabled = true;
        try {
            const response = await post(resetUrl, {});
            const extensions = response.settings.excluded_extensions || [];
            form.elements.excludedExtensions.value = extensions.join('\n');
            // Deliberately do not toggle the document-filter checkbox.
            setMessage(response.message, false);
        } catch (error) {
            setMessage(error.message, true);
        } finally {
            button.disabled = false;
        }
    });
})();
