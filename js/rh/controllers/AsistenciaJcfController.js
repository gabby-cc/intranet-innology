import { AsistenciaJcfModel, lunesDe } from '../models/AsistenciaJcfModel.js';
import { AsistenciaJcfView } from '../views/AsistenciaJcfView.js';

const hoyIso = () => new Date().toLocaleDateString('en-CA');

export class AsistenciaJcfController {
    /** obtenerJovenes(incluirId): jóvenes activos (más ese, aunque esté inactivo) como [{ id, nombre }] */
    constructor({ obtenerJovenes }) {
        this.model = new AsistenciaJcfModel();
        this.view = new AsistenciaJcfView();
        this.obtenerJovenes = obtenerJovenes;

        this.lunes = lunesDe();
        this.editandoId = null;
        this.expedienteJovenId = null;

        this.conectarEventos();
        this.cargar();
    }

    conectarEventos() {
        const v = this.view;
        v.alCambiarFiltros(() => this.pintarHistorial());
        v.alRegistrar(() => this.nuevo());
        v.alPaseLista(() => this.abrirPase());
        v.alMoverSemana((paso) => {
            if (paso === 0) this.lunes = lunesDe();
            else this.lunes.setDate(this.lunes.getDate() + paso * 7);
            this.pintarSemana();
        });
        v.alClicAccion((accion, d) => {
            if (accion === 'editar') this.editar(d.id);
            else if (accion === 'registrar') this.nuevo(Number(d.joven), d.fecha);
        });
        v.alFiltrarPanel(() => this.pintarExpediente());
        v.alCerrarModal(() => v.cerrarModal());
        v.alGuardar(() => this.guardar());
        v.alCerrarPase(() => v.cerrarPase());
        v.alCambiarFechaPase((fecha) => v.renderPase(this.filasPase(fecha)));
        v.alGuardarPase(() => this.guardarPase());
    }

    async cargar() {
        try {
            await this.model.cargar();
            this.view.renderHorario(this.model.horario);
            this.refrescar();
        } catch (error) {
            this.view.mostrarError(error.message);
        }
    }

    // Tras importar el Excel: recarga y deja a la vista la semana del último día importado
    async mostrarSemanaDe(fecha) {
        this.lunes = lunesDe(new Date(fecha + 'T00:00:00'));
        await this.cargar();
    }

    refrescar() {
        this.pintarSemana();
        this.pintarHistorial();
        this.pintarExpediente();
    }

    pintarSemana() { this.view.renderSemana(this.model.resumenSemanal(this.lunes, this.obtenerJovenes())); }
    pintarHistorial() { this.view.renderHistorial(this.model.filtrar(this.view.obtenerFiltros())); }

    mostrarEnExpediente(jovenId) {
        this.expedienteJovenId = Number(jovenId);
        this.view.renderPanel(this.expedienteJovenId);
        this.pintarExpediente();
    }

    pintarExpediente() {
        const jovenId = this.expedienteJovenId;
        if (!jovenId) return;
        const registros = this.model.filtrar({ ...this.view.obtenerFiltrosPanel(), jovenId });
        const lunes = lunesDe().toLocaleDateString('en-CA');
        const semana = this.model.filtrar({ desde: lunes, hasta: hoyIso(), jovenId });
        this.view.actualizarPanel(registros, this.model.resumen(registros), this.model.resumen(semana).retardos);
    }

    /* ---------- Un registro ---------- */
    nuevo(jovenId = null, fecha = null) {
        this.editandoId = null;
        this.view.abrirModal({ jovenes: this.obtenerJovenes(jovenId), jovenId, fecha });
    }

    editar(id) {
        const registro = this.model.obtener(id);
        if (!registro) return;
        this.editandoId = registro.id;
        this.view.abrirModal({ jovenes: this.obtenerJovenes(registro.joven_id), registro });
    }

    validar(d) {
        if (!d.joven_id) return 'Selecciona un joven.';
        if (!d.fecha) return 'La fecha es obligatoria.';
        if (d.fecha > hoyIso()) return 'No se puede registrar asistencia de un día que aún no llega.';
        if (d.asistencia === 'Asistio' && !d.entrada) return 'Si asistió, la hora de entrada es obligatoria.';
        const existente = this.model.delDia(d.joven_id, d.fecha);
        if (existente && existente.id !== this.editandoId) {
            return 'Ese joven ya tiene asistencia registrada en esa fecha. Edita el registro existente.';
        }
        return null;
    }

    async guardar() {
        const datos = this.view.leerFormulario();
        const error = this.validar(datos);
        if (error) { alert(error); return; }

        this.view.bloquear('btn-guardar-jcf-asistencia', true);
        try {
            await this.model.guardar({ id: this.editandoId || 0, ...datos });
            this.view.cerrarModal();
            this.refrescar();
        } catch (e) {
            alert('No se pudo guardar: ' + e.message);
        } finally {
            this.view.bloquear('btn-guardar-jcf-asistencia', false, 'Guardar');
        }
    }

    /* ---------- Pase de lista ---------- */
    filasPase(fecha) {
        return this.obtenerJovenes().map((j) => ({ ...j, registro: this.model.delDia(j.id, fecha) }));
    }

    abrirPase() {
        const hoy = hoyIso();
        this.view.abrirPase(hoy, this.filasPase(hoy));
    }

    async guardarPase() {
        const { fecha, registros } = this.view.leerPase();
        if (!fecha) { alert('La fecha es obligatoria.'); return; }
        if (fecha > hoyIso()) { alert('No se puede pasar lista de un día que aún no llega.'); return; }
        if (registros.length === 0) { alert('Marca la asistencia de al menos un joven.'); return; }
        const sinHora = registros.find((r) => r.asistencia === 'Asistio' && !r.entrada);
        if (sinHora) { alert(`Falta la hora de entrada de ${sinHora.nombre}.`); return; }

        this.view.bloquear('btn-guardar-jcf-pase', true);
        try {
            await this.model.paseLista(fecha, registros.map(({ nombre, ...r }) => r));
            this.view.cerrarPase();
            this.refrescar();
        } catch (e) {
            alert('No se pudo guardar: ' + e.message);
        } finally {
            this.view.bloquear('btn-guardar-jcf-pase', false, 'Guardar pase de lista');
        }
    }
}
