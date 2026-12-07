import { DocumentModel } from '../models/DocumentModel.js';
import { DocumentView } from '../views/DocumentView.js';

/**
 * Pantalla Documentos. Los documentos y los permisos vienen del servidor (php/documentos/);
 * los avisos a los demás también los crea el servidor al subir un archivo.
 */
export class DocumentController {
    constructor(model) {
        this.model = model || new DocumentModel();
        this.view = new DocumentView();
        this.init();
    }

    filtrados() {
        const filterText = document.getElementById('filter-docs');
        const filterFolder = document.getElementById('filter-doc-folder');
        const term = (filterText ? filterText.value : '').toLowerCase().trim();
        const carpeta = filterFolder ? filterFolder.value : 'todas';

        return this.model.getVisibleDocuments().filter(doc => {
            const matchText = !term || doc.name.toLowerCase().includes(term) ||
                doc.author.toLowerCase().includes(term) || doc.folder.toLowerCase().includes(term);
            const matchFolder = carpeta === 'todas' || doc.folder === carpeta;
            return matchText && matchFolder;
        });
    }

    render() {
        this.view.renderDocuments(this.filtrados());
    }

    async recargar() {
        try {
            await this.model.cargar();
            this.render();
        } catch (error) {
            console.error('No se pudieron cargar los documentos:', error);
            this.view.renderDocuments([], 'No se pudieron cargar los documentos: ' + error.message);
        }
    }

    init() {
        // Los adjuntos de tickets aparecen en su propia carpeta
        const filterFolder = document.getElementById('filter-doc-folder');
        if (filterFolder && !filterFolder.querySelector('option[value="Tickets"]')) {
            filterFolder.add(new Option('Tickets (adjuntos)', 'Tickets'));
        }

        this.view.renderDocuments([], 'Cargando documentos...');
        this.recargar();

        const filterText = document.getElementById('filter-docs');
        if (filterText) filterText.addEventListener('input', () => this.render());
        if (filterFolder) filterFolder.addEventListener('change', () => this.render());

        const modal = document.getElementById('doc-modal');
        const btnAbrir = document.getElementById('btn-abrir-modal-doc');
        const btnCerrar = document.getElementById('btn-cerrar-modal-doc');
        const btnCancelar = document.getElementById('btn-cancelar-modal-doc');

        if (btnAbrir) {
            btnAbrir.addEventListener('click', () => {
                document.getElementById('doc-file-input').value = '';
                document.getElementById('doc-name-input').value = '';
                modal.classList.add('active');
            });
        }

        const closeModal = () => modal.classList.remove('active');
        if (btnCerrar) btnCerrar.addEventListener('click', closeModal);
        if (btnCancelar) btnCancelar.addEventListener('click', closeModal);

        const btnSubmit = document.getElementById('btn-submit-doc');
        if (btnSubmit) {
            btnSubmit.addEventListener('click', async () => {
                const fileInput = document.getElementById('doc-file-input');
                const nombre = document.getElementById('doc-name-input').value.trim();
                const carpeta = document.getElementById('doc-folder-select').value;

                if (fileInput.files.length === 0) {
                    alert('Por favor, selecciona un archivo.');
                    return;
                }
                if (fileInput.files[0].size > 10 * 1024 * 1024) {
                    alert('El archivo pesa más de 10 MB.');
                    return;
                }

                btnSubmit.disabled = true;
                try {
                    await this.model.subir(fileInput.files[0], nombre, carpeta);
                } catch (error) {
                    alert('No se pudo subir el documento: ' + error.message);
                    return;
                } finally {
                    btnSubmit.disabled = false;
                }

                this.render();
                closeModal();
                if (window.recargarNotificaciones) window.recargarNotificaciones();
            });
        }

        // Al adjuntar archivos a un ticket, o al cambiar los tickets visibles, se vuelve a consultar
        document.addEventListener('documentAdded', () => this.recargar());
    }
}
