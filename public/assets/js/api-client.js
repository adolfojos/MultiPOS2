export class ApiClient {
    constructor() {
        this.baseUrl = this.detectBaseUrl();
        this.token = localStorage.getItem('multipos2_token') || '';
    }

    detectBaseUrl() {
        const path = window.location.pathname;
        const appIndex = path.indexOf('/app');
        if (appIndex !== -1) {
            return path.slice(0, appIndex);
        }
        return path.replace(/\/$/, '');
    }

    setToken(token) {
        this.token = token;
        if (token) {
            localStorage.setItem('multipos2_token', token);
        } else {
            localStorage.removeItem('multipos2_token');
        }
    }

    async request(method, endpoint, body = null) {
        const headers = { 'Accept': 'application/json' };
        if (this.token) {
            headers['Authorization'] = `Bearer ${this.token}`;
        }
        if (body !== null) {
            headers['Content-Type'] = 'application/json';
        }

        const response = await fetch(`${this.baseUrl}${endpoint}`, {
            method,
            headers,
            body: body !== null ? JSON.stringify(body) : undefined,
        });

        const contentType = response.headers.get('Content-Type') || '';
        if (contentType.includes('application/json')) {
            const payload = await response.json();
            if (!response.ok) {
                throw new Error(payload?.error?.message || `Error HTTP ${response.status}`);
            }
            return payload;
        }

        const text = await response.text();
        if (!response.ok) {
            throw new Error(text || `Error HTTP ${response.status}`);
        }
        return text;
    }

    async downloadFile(endpoint, fallbackFilename) {
        const response = await fetch(`${this.baseUrl}${endpoint}`, {
            method: 'GET',
            headers: { 'Authorization': `Bearer ${this.token}` },
            cache: 'no-store',
        });
        await this._saveResponseAsFile(response, fallbackFilename);
    }

    async downloadPostFile(endpoint, body, fallbackFilename) {
        const response = await fetch(`${this.baseUrl}${endpoint}`, {
            method: 'POST',
            headers: {
                'Authorization': `Bearer ${this.token}`,
                'Content-Type': 'application/json',
            },
            cache: 'no-store',
            body: JSON.stringify(body),
        });
        await this._saveResponseAsFile(response, fallbackFilename);
    }

    async _saveResponseAsFile(response, fallbackFilename) {
        const contentType = response.headers.get('Content-Type') || '';

        if (!response.ok) {
            if (contentType.includes('application/json')) {
                const payload = await response.json().catch(() => null);
                throw new Error(payload?.error?.message || `No se pudo descargar el archivo (HTTP ${response.status})`);
            }
            throw new Error(`No se pudo descargar el archivo (HTTP ${response.status})`);
        }

        if (contentType.includes('text/html') || contentType.includes('application/json')) {
            throw new Error('La respuesta del servidor no corresponde a un archivo descargable.');
        }

        const buffer = await response.arrayBuffer();
        if (buffer.byteLength === 0) {
            throw new Error('El archivo generado esta vacio.');
        }

        let filename = fallbackFilename;
        const disposition = response.headers.get('Content-Disposition') || '';
        const match = disposition.match(/filename\*?=(?:UTF-8''|")?([^";\r\n]+)"?/i);
        if (match && match[1]) {
            try {
                filename = decodeURIComponent(match[1].trim());
            } catch {
                filename = match[1].trim();
            }
        }

        const mime = contentType.split(';')[0].trim() || 'application/octet-stream';
        const blob = new Blob([buffer], { type: mime });

        // En contextos HTTPS compatibles (Chrome/Edge), abrir dialogo nativo "Guardar como" cuando este disponible
        if (typeof window.showSaveFilePicker === 'function') {
            try {
                const ext = filename.includes('.') ? `.${filename.split('.').pop().toLowerCase()}` : '';
                const pickerOpts = { suggestedName: filename };
                if (ext === '.xlsx') {
                    pickerOpts.types = [{
                        description: 'Libro de Excel (.xlsx)',
                        accept: { 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': ['.xlsx'] },
                    }];
                } else if (ext === '.csv') {
                    pickerOpts.types = [{
                        description: 'Archivo CSV (.csv)',
                        accept: { 'text/csv': ['.csv'] },
                    }];
                }
                const handle = await window.showSaveFilePicker(pickerOpts);
                const writable = await handle.createWritable();
                await writable.write(blob);
                await writable.close();
                return;
            } catch (err) {
                if (err && err.name === 'AbortError') {
                    return;
                }
                // Si el navegador rechaza el picker (ej. gesto expirado o politica), continuar con descarga estandar
            }
        }

        const url = URL.createObjectURL(blob);

        const a = document.createElement('a');
        a.style.display = 'none';
        a.href = url;
        a.download = filename;
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();

        // No revocar sincronamente: Chromium/Brave PWA cancela la descarga si el Blob URL se libera antes de que el gestor la lea
        window.setTimeout(() => {
            a.remove();
        }, 1000);
        window.setTimeout(() => {
            URL.revokeObjectURL(url);
        }, 60000);
    }

    async openTicket(saleId, format = 'html') {
        const content = await this.request('GET', `/api/v1/sales/${saleId}/ticket?format=${format}`);
        const win = window.open('', '_blank', 'width=420,height=680');
        if (win) {
            if (format === 'html') {
                win.document.write(content);
            } else {
                win.document.write(`<pre style="font-family:monospace;padding:12px;">${content}</pre>`);
            }
            win.document.close();
        }
    }
}
