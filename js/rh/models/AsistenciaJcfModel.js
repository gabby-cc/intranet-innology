import { api } from '../api.js';
import { norm } from './HorasModel.js';

/*
 * Asistencia y retardos de Jóvenes Construyendo el Futuro (php/rh/asistencia_jcf.php, sql/011).
 * A propósito NO hay cálculo de horas: los JCF tienen un periodo de participación establecido.
 * Solo importa si asistieron cada día y si llegaron tarde.
 */

// En la base: 'Asistio' | 'Falta' | 'Justificada'
export const ASISTENCIA_TEXTO = { Asistio: 'Asistió', Falta: 'Falta', Justificada: 'Justificada' };

export const esRetardoJcf = (r) => r.asistencia === 'Asistio' && (r.retardo_min ?? 0) > 0;

/** Estado que se muestra: 'Puntual' | 'Retardo' | 'Falta' | 'Justificada' */
export function estadoJcf(r) {
    if (r.asistencia === 'Falta') return 'Falta';
    if (r.asistencia === 'Justificada') return 'Justificada';
    return esRetardoJcf(r) ? 'Retardo' : 'Puntual';
}

/* ---------- Semanas (de lunes a domingo, en fechas locales AAAA-MM-DD) ---------- */
const iso = (d) => d.toLocaleDateString('en-CA');

export function lunesDe(fecha = new Date()) {
    const d = new Date(fecha.getFullYear(), fecha.getMonth(), fecha.getDate());
    const dia = (d.getDay() + 6) % 7;   // lunes = 0 ... domingo = 6
    d.setDate(d.getDate() - dia);
    return d;
}

/** Los 7 días (AAAA-MM-DD) de la semana que empieza en `lunes`. */
export function diasDeSemana(lunes) {
    return Array.from({ length: 7 }, (_, i) => {
        const d = new Date(lunes);
        d.setDate(d.getDate() + i);
        return iso(d);
    });
}

export class AsistenciaJcfModel {
    constructor() {
        this.lista = [];
        this.horario = { entrada: null, tolerancia: null };
    }

    async cargar() {
        const datos = await api('asistencia_jcf.php');
        this.lista = datos.registros || [];
        this.horario = datos.horario || this.horario;
        return this.lista;
    }

    obtener(id) {
        return this.lista.find((r) => r.id === Number(id));
    }

    delDia(jovenId, fecha) {
        return this.lista.find((r) => r.joven_id === Number(jovenId) && r.fecha === fecha);
    }

    /** estado: 'todos' | 'Puntual' | 'Retardo' | 'Falta' | 'Justificada';  activo: 'activos' | 'inactivos' | 'todos' */
    filtrar({ texto = '', desde = '', hasta = '', estado = 'todos', activo = 'activos', jovenId = null } = {}) {
        const buscar = norm(texto);
        return this.lista.filter((r) => {
            const jovenActivo = Number(r.joven_activo ?? 1) === 1;
            if (jovenId !== null && r.joven_id !== Number(jovenId)) return false;
            if (jovenId === null && activo === 'activos' && !jovenActivo) return false;
            if (jovenId === null && activo === 'inactivos' && jovenActivo) return false;
            if (buscar && !norm(r.joven_nombre).includes(buscar)) return false;
            if (desde && r.fecha < desde) return false;
            if (hasta && r.fecha > hasta) return false;
            if (estado !== 'todos' && estadoJcf(r) !== estado) return false;
            return true;
        });
    }

    /** Conteos de una lista de registros (sin horas). */
    resumen(registros) {
        const cuenta = (e) => registros.filter((r) => estadoJcf(r) === e).length;
        return {
            asistencias: registros.filter((r) => r.asistencia === 'Asistio').length,
            puntuales: cuenta('Puntual'),
            retardos: cuenta('Retardo'),
            faltas: cuenta('Falta'),
            justificadas: cuenta('Justificada'),
        };
    }

    /**
     * Resumen de una semana por joven: qué pasó cada día y sus totales.
     * jovenes: [{ id, nombre }] (los que se deben listar aunque no tengan registros esa semana)
     */
    resumenSemanal(lunes, jovenes) {
        const dias = diasDeSemana(lunes);
        const registros = this.filtrar({ desde: dias[0], hasta: dias[6] });   // solo jóvenes activos

        // Jóvenes a mostrar: los indicados + cualquiera que tenga registros esa semana
        const porId = new Map(jovenes.map((j) => [Number(j.id), { id: Number(j.id), nombre: j.nombre }]));
        registros.forEach((r) => { if (!porId.has(r.joven_id)) porId.set(r.joven_id, { id: r.joven_id, nombre: r.joven_nombre }); });

        const filas = [...porId.values()].map((j) => {
            const suyos = registros.filter((r) => r.joven_id === j.id);
            return {
                ...j,
                dias: dias.map((f) => suyos.find((r) => r.fecha === f) || null),
                ...this.resumen(suyos),
            };
        }).sort((a, b) => b.retardos - a.retardos || a.nombre.localeCompare(b.nombre));

        return { dias, filas, totales: this.resumen(registros) };
    }

    async guardar(datos) {
        await api('asistencia_jcf.php', { method: 'POST', body: { accion: 'guardar', ...datos } });
        await this.cargar();
    }

    async paseLista(fecha, registros) {
        const r = await api('asistencia_jcf.php', { method: 'POST', body: { accion: 'pase_lista', fecha, registros } });
        await this.cargar();
        return r;
    }
}
