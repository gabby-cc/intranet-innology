import { esc } from '../servidor.js';

export class DocumentView {
    constructor() {
        this.tableBody = document.getElementById('docs-tbody');
    }

    renderDocuments(documents, mensajeVacio = 'No hay documentos para mostrar.') {
        if (!this.tableBody) return;

        if (!documents || documents.length === 0) {
            this.tableBody.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:30px;color:#9CA3AF;">${esc(mensajeVacio)}</td></tr>`;
            return;
        }

        const iconos = { pdf: ['pdf', 'PDF'], excel: ['excel', 'XLSX'], word: ['word', 'DOCX'] };

        this.tableBody.innerHTML = documents.map(doc => {
            const [iconClass, iconText] = iconos[doc.type] || ['default', 'FILE'];
            const fecha = String(doc.date || '').split(' ').slice(0, 2).map(esc).join('<br>');
            return `
                <tr>
                    <td>
                        <div style="display: flex; align-items: center; gap: 15px;">
                            <div class="doc-icon-badge ${iconClass}" style="width: 45px; height: 45px; display: flex; align-items: center; justify-content: center; border-radius: 8px; font-weight: 700; font-size: 0.75rem;">
                                ${iconText}
                            </div>
                            <div style="display: flex; flex-direction: column;">
                                <strong style="font-weight: 500; color: var(--text-dark);">${esc(doc.name)}</strong>
                                <span style="font-size: 0.75rem; color: var(--text-light);">${esc(doc.size)}</span>
                            </div>
                        </div>
                    </td>
                    <td>${esc(doc.folder)}</td>
                    <td>${esc(doc.author)}</td>
                    <td>${fecha}</td>
                    <td>${esc(doc.origin)}</td>
                    <td><a href="${esc(doc.url)}" class="btn-secondary" style="text-decoration: none; font-size: 0.8rem; padding: 6px 12px;">Descargar</a></td>
                </tr>`;
        }).join('');
    }
}
