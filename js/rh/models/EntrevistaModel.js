import { api } from '../api.js';

export const ESTATUS = {
    Programada: 'Programada',
    Realizada: 'Realizada',
    Cancelada: 'Cancelada',
    'No asistio': 'No asistió',
};

export class EntrevistaModel {
    constructor() {
        this.lista = [];
    }

    async cargar() {
        this.lista = await api('entrevistas.php');
        return this.lista;
    }

    obtener(id) {
        return this.lista.find((e) => e.id === Number(id));
    }

    // Entrevistas de un día (formato AAAA-MM-DD) para el calendario
    delDia(fecha) {
        return this.lista.filter((e) => e.fecha === fecha);
    }

    // Historial de un candidato para su expediente (la más reciente primero)
    deCandidato(tipo, candidatoId) {
        return this.lista
            .filter((e) => e.tipo === tipo && e.candidato_id === Number(candidatoId))
            .sort((a, b) => b.filtro - a.filtro);
    }

    // activo: 'activos' (por defecto) | 'inactivos' | 'todos'  → según el candidato (sql/010)
    filtrar({ texto = '', tipo = 'todos', estatus = 'todos', desde = '', hasta = '', activo = 'activos' } = {}) {
        const buscar = texto.toLowerCase().trim();
        return this.lista.filter((e) => {
            const candidatoActivo = Number(e.candidato_activo ?? 1) === 1;
            if (activo === 'activos' && !candidatoActivo) return false;
            if (activo === 'inactivos' && candidatoActivo) return false;
            if (buscar && !e.candidato_nombre.toLowerCase().includes(buscar)) return false;
            if (tipo !== 'todos' && e.tipo !== tipo) return false;
            if (estatus !== 'todos' && e.estatus !== estatus) return false;
            if (desde && e.fecha < desde) return false;
            if (hasta && e.fecha > hasta) return false;
            return true;
        });
    }

    // Responsables posibles y dirección de las instalaciones (para el formulario)
    opciones() { return api('entrevistas.php?opciones=1'); }

    // Las operaciones devuelven { id, correo }: correo = cómo salió el envío (o null si no se pidió)
    async enviar(body) {
        const r = await api('entrevistas.php', { method: 'POST', body });
        await this.cargar();
        return r;
    }

    crear(datos) { return this.enviar({ accion: 'crear', ...datos }); }

    enviarCorreo(id) { return this.enviar({ accion: 'enviar_correo', id }); }

    actualizar(id, datos) { return this.enviar({ accion: 'actualizar', id, ...datos }); }

    cambiarEstatus(id, estatus) { return this.enviar({ accion: 'cambiar_estatus', id, estatus }); }
}