import { api } from '../api.js';

export const TIPOS_PERSONAL = ['Trainee', 'JCF', 'Interno', 'Externo'];

// Quita acentos y mayúsculas para buscar
const norm = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();

export const nombreCompleto = (p) => [p.nombre, p.apellido_paterno, p.apellido_materno].filter(Boolean).join(' ');

export class PersonalModel {
    constructor() {
        this.lista = [];
    }

    // Se traen activos e inactivos: la tabla filtra aquí, y Entrevistas/Horas también necesitan a los inactivos
    async cargar() {
        this.lista = await api('personal.php?activo=todos');
        return this.lista;
    }

    obtener(id) {
        return this.lista.find((p) => p.id === Number(id));
    }

    /** Expediente actualizado desde el servidor (incluye las horas cumplidas del Trainee). */
    async expediente(id) {
        return api(`personal.php?id=${Number(id)}`);
    }

    deTipo(tipo) {
        return this.lista.filter((p) => p.tipo === tipo);
    }

    /** activo: 'activos' (por defecto) | 'inactivos' | 'todos' */
    porActivo(activo = 'activos') {
        if (activo === 'todos') return this.lista;
        const quiero = activo === 'inactivos' ? 0 : 1;
        return this.lista.filter((p) => Number(p.activo ?? 1) === quiero);
    }

    filtrar({ texto = '', tipo = 'todos', activo = 'activos' } = {}) {
        const buscar = norm(texto);
        return this.porActivo(activo).filter((p) => {
            if (tipo !== 'todos' && p.tipo !== tipo) return false;
            if (buscar) {
                const enTexto = [nombreCompleto(p), p.correo, p.telefono, p.universidad, p.carrera, p.profesion].map(norm).join(' ');
                if (!enTexto.includes(buscar)) return false;
            }
            return true;
        });
    }

    // Contadores por tipo; siguen al filtro Activo/Inactivo
    contarPorTipo(activo = 'activos') {
        const lista = this.porActivo(activo);
        const cuenta = { total: lista.length };
        TIPOS_PERSONAL.forEach((t) => { cuenta[t] = lista.filter((p) => p.tipo === t).length; });
        return cuenta;
    }

    async crear(datos) {
        const { id } = await api('personal.php', { method: 'POST', body: { accion: 'crear', ...datos } });
        await this.cargar();
        return id;
    }

    async editar(id, datos) {
        await api('personal.php', { method: 'POST', body: { accion: 'editar', id, ...datos } });
        await this.cargar();
    }

    async cambiarActivo(id, activo) {
        await api('personal.php', { method: 'POST', body: { accion: 'cambiar_activo', id, activo: String(activo) } });
        await this.cargar();
    }

    async proyeccion() {
        return api('proyeccion.php');
    }
}
