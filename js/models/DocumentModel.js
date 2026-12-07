import { pedir, fechaSQL, tamanoLegible } from '../servidor.js';

/**
 * Documentos: viven en la base de datos y los archivos en el servidor (php/documentos/).
 * Incluye los documentos del módulo Documentos y los adjuntos de los tickets que el usuario puede ver.
 * Quién ve qué lo decide el servidor; aquí solo se guarda la copia que devolvió.
 *
 * Copia en memoria COMPARTIDA por todas las instancias (main.js, buscador global...).
 */

const estado = { documentos: [] };

function aDocumentoUI(d) {
    const fecha = fechaSQL(d.fecha);
    const valida = !isNaN(fecha.getTime());
    return {
        ...d,
        subidoPor: d.author,
        date: valida ? fecha.toLocaleDateString('es-ES', { day: 'numeric', month: 'short', year: 'numeric' }) : String(d.fecha || ''),
        fechaISO: String(d.fecha || '').slice(0, 10),
        size: tamanoLegible(d.bytes),
    };
}

export class DocumentModel {

    async cargar() {
        const data = await pedir('php/documentos/listar.php');
        estado.documentos = (data.documentos || []).map(aDocumentoUI);
        return estado.documentos;
    }

    getAllDocuments() {
        return estado.documentos;
    }

    // Se conserva la firma anterior: el servidor ya filtró por usuario
    getVisibleDocuments() {
        return estado.documentos;
    }

    searchDocuments(query, base = estado.documentos) {
        const term = query.toLowerCase();
        return base.filter(doc =>
            doc.name.toLowerCase().includes(term) ||
            doc.folder.toLowerCase().includes(term) ||
            doc.author.toLowerCase().includes(term)
        );
    }

    /** Sube un archivo al módulo Documentos. Lanza Error si el servidor lo rechaza. */
    async subir(file, nombre, carpeta) {
        const formData = new FormData();
        formData.append('archivo', file);
        formData.append('nombre', nombre || '');
        formData.append('carpeta', carpeta);
        const data = await pedir('php/documentos/subir.php', { formData });
        estado.documentos = (data.documentos || []).map(aDocumentoUI);
        return estado.documentos;
    }
}
