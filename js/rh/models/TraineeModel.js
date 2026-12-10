import { api } from '../api.js';

export class TraineeModel {
    constructor() {
        this.lista = [];
    }

    async cargar() {
        this.lista = await api('trainees.php');
        return this.lista;
    }

    obtener(id) {
        return this.lista.find((t) => t.id === Number(id));
    }

    /** activo: 'activos' (por defecto) | 'inactivos' | 'todos' */
    porActivo(activo = 'activos') {
        if (activo === 'todos') return this.lista;
        const quiero = activo === 'inactivos' ? 0 : 1;
        return this.lista.filter((t) => Number(t.activo ?? 1) === quiero);
    }

    filtrar({ texto = '', estatus = 'todos', universidad = '', carrera = '', turno = 'todos', activo = 'activos' } = {}) {
        const buscar = texto.toLowerCase().trim();
        const uni = universidad.toLowerCase().trim();
        const car = carrera.toLowerCase().trim();

        return this.porActivo(activo).filter((t) => {
            if (buscar && !`${t.nombre} ${t.apellidos}`.toLowerCase().includes(buscar)) return false;
            if (uni && !(t.universidad || '').toLowerCase().includes(uni)) return false;
            if (car && !(t.carrera || '').toLowerCase().includes(car)) return false;
            if (estatus !== 'todos' && t.estatus !== estatus) return false;
            if (turno !== 'todos' && t.turno !== turno) return false;
            return true;
        });
    }

    // Los contadores de arriba siguen al filtro Activo/Inactivo (por defecto cuentan solo activos)
    contarPorEstatus(activo = 'activos') {
        const lista = this.porActivo(activo);
        const cuenta = (e) => lista.filter((t) => t.estatus === e).length;
        return {
            total: lista.length,
            pendientes: cuenta('Pendiente'),
            aprobados: cuenta('Aprobado'),
            rechazados: cuenta('Rechazado'),
        };
    }

    async crear(datos) {
        await api('trainees.php', { method: 'POST', body: { accion: 'crear', ...datos } });
        await this.cargar();
    }

    async actualizar(id, datos) {
        await api('trainees.php', { method: 'POST', body: { accion: 'actualizar', id, ...datos } });
        await this.cargar();
    }

    async cambiarActivo(id, activo) {
        await api('trainees.php', { method: 'POST', body: { accion: 'cambiar_activo', id, activo: String(activo) } });
        await this.cargar();
    }

    async cambiarEstatus(id, estatus) {
        await api('trainees.php', { method: 'POST', body: { accion: 'cambiar_estatus', id, estatus } });
        await this.cargar();
    }
}