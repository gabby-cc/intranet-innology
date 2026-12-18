import { PersonalModel } from '../models/PersonalModel.js';
import { PersonalView } from '../views/PersonalView.js';
import { avisarDuplicado, quitarAviso } from '../../avisoDuplicado.js';
import { ProyeccionView } from '../views/ProyeccionView.js';

const POR_PAGINA = 8;

/** "Personal" de RH: lista con filtros, alta por tipo, expediente y proyección de términos. */
export class PersonalController {
    /**
     * @param navegar           función (vista) que cambia de pantalla
     * @param alCambiar         se llama cada vez que cambia la lista (Entrevistas, Horas y el Inicio la usan)
     * @param alAbrirExpediente se llama con la persona cuyo expediente se abrió (para llenar sus pestañas)
     */
    constructor({ navegar, alCambiar = () => {}, alAbrirExpediente = () => {} }) {
        this.model = new PersonalModel();
        this.view = new PersonalView();
        this.proyeccion = new ProyeccionView();
        this.navegar = navegar;
        this.alCambiar = alCambiar;
        this.alAbrirExpediente = alAbrirExpediente;

        this.pagina = 1;
        this.editandoId = null;
        this.expedienteId = null;
        this.pestana = 'lista';

        this.conectarEventos();
        this.cargar();
    }

    conectarEventos() {
        const v = this.view;

        v.alCambiarFiltros(() => { this.pagina = 1; this.refrescar(); });
        v.alClicNuevo(() => { this.editandoId = null; v.abrirModal(); });
        v.alCerrarModal(() => this.cerrarModal());
        v.alGuardar(() => this.guardar());
        v.alClicTabla((accion, id) => { if (accion === 'ver') this.mostrarExpediente(id); });
        v.alVolver(() => this.volver());
        v.alEditarExpediente(() => this.editarDesdeExpediente());
        v.alCambiarActivoExpediente((activo) => this.cambiarActivo(activo));
        v.alCambiarPestanaPersonal((pestana) => this.cambiarPestana(pestana));

        // Al registrar o corregir horas cambia la fecha de término del expediente abierto
        window.addEventListener('rhAccion', (e) => {
            if (e.detail?.tipo === 'horas' && this.expedienteId) this.pintarExpediente(this.expedienteId);
        });
    }

    async cargar() {
        try {
            await this.model.cargar();
            this.refrescar();
        } catch (error) {
            this.view.mostrarError(error.message);
        }
    }

    refrescar() {
        const filtros = this.view.obtenerFiltros();
        const filtrados = this.model.filtrar(filtros);
        const totalPaginas = Math.max(1, Math.ceil(filtrados.length / POR_PAGINA));
        if (this.pagina > totalPaginas) this.pagina = totalPaginas;

        const inicio = (this.pagina - 1) * POR_PAGINA;
        const fin = inicio + POR_PAGINA;

        this.view.renderContadores(this.model.contarPorTipo(filtros.activo));
        this.view.renderTabla(filtrados.slice(inicio, fin));
        this.view.renderPaginacion(
            {
                pagina: this.pagina,
                totalPaginas,
                desde: filtrados.length === 0 ? 0 : inicio + 1,
                hasta: Math.min(fin, filtrados.length),
                total: filtrados.length,
            },
            (nuevaPagina) => { this.pagina = nuevaPagina; this.refrescar(); }
        );

        this.alCambiar(this.model.lista);
        if (this.pestana === 'proyeccion') this.cargarProyeccion();

        // Avisa al inicio de la intranet (cumpleaños y próximos eventos). Los datos se pasan por alCambiar,
        // no se guardan en el navegador (son datos personales).
        window.dispatchEvent(new Event('rhDataUpdated'));
    }

    /* ---------- Pestaña Proyección ---------- */
    cambiarPestana(pestana) {
        this.pestana = pestana;
        this.view.activarPestanaPersonal(pestana);
        if (pestana === 'proyeccion') this.cargarProyeccion();
    }

    async cargarProyeccion() {
        this.proyeccion.mostrarCargando();
        try {
            this.proyeccion.render(await this.model.proyeccion());
        } catch (e) {
            this.proyeccion.mostrarError(e.message);
        }
    }

    /* ---------- Guardar (alta o edición) ---------- */
    validar(d) {
        if (!d.tipo) return 'Elige el tipo de personal.';
        if (!d.nombre || !d.apellido_paterno) return 'El nombre y el apellido paterno son obligatorios.';
        if (d.tipo === 'Trainee' && !d.telefono) return 'El teléfono es obligatorio.';
        if (d.telefono && !/^[0-9+\-\s()]{7,20}$/.test(d.telefono)) return 'El teléfono no tiene un formato válido.';
        if (d.tipo === 'Trainee') {
            if (!d.universidad) return 'La universidad es obligatoria.';
            if (!d.carrera) return 'La carrera es obligatoria.';
            if (!d.turno) return 'El turno es obligatorio.';
            if (d.horas_requeridas && !/^\d+$/.test(d.horas_requeridas)) return 'Las horas requeridas deben ser un número entero.';
        }
        if (d.tipo !== 'Trainee' && !d.profesion) return 'La profesión o puesto es obligatoria.';
        return null;
    }

    /** forzar = eligió "Guardar de todos modos" en el aviso de registro duplicado. */
    async guardar(forzar = false) {
        const datos = this.view.leerFormulario();
        const error = this.validar(datos);
        if (error) { alert(error); return; }
        if (forzar) datos.guardarDuplicado = true;

        quitarAviso(this.view.modal);
        this.view.bloquearGuardar(true);
        try {
            if (this.editandoId) await this.model.editar(this.editandoId, datos);
            else await this.model.crear(datos);
            window.dispatchEvent(new Event('rhActivoCambiado'));   // por si cambió Activo / Inactivo

            this.cerrarModal();
            this.refrescar();

            // Si estaba abierto el expediente, se actualiza con los datos nuevos
            if (this.expedienteId) await this.pintarExpediente(this.expedienteId);
        } catch (e) {
            if (!avisarDuplicado(this.view.modal, e, () => this.guardar(true))) alert('No se pudo guardar: ' + e.message);
        } finally {
            this.view.bloquearGuardar(false);
        }
    }

    cerrarModal() {
        quitarAviso(this.view.modal);
        this.view.cerrarModal();
        this.editandoId = null;
    }

    /* ---------- Expediente ---------- */
    async pintarExpediente(id) {
        let persona = this.model.obtener(id);
        if (!persona) return null;
        this.view.renderExpediente(persona);
        try {
            persona = await this.model.expediente(id);   // trae las horas cumplidas del Trainee
            if (this.expedienteId === persona.id) this.view.renderExpediente(persona);
        } catch (e) {
            console.warn('No se pudo actualizar el expediente:', e);
        }
        return persona;
    }

    async mostrarExpediente(id) {
        const persona = this.model.obtener(id);
        if (!persona) return;
        this.expedienteId = persona.id;
        this.view.activarPestana('general');
        this.navegar('view-rh-expediente');
        this.alAbrirExpediente(persona);
        await this.pintarExpediente(persona.id);
    }

    volver() {
        this.expedienteId = null;
        this.navegar('view-rh-personal');
    }

    editarDesdeExpediente() {
        const persona = this.model.obtener(this.expedienteId);
        if (!persona) { alert('No se encontró a la persona.'); return; }
        this.editandoId = persona.id;
        this.view.abrirModal(persona);
    }

    async cambiarActivo(activo) {
        if (!this.expedienteId) return;
        try {
            await this.model.cambiarActivo(this.expedienteId, activo);
            window.dispatchEvent(new Event('rhActivoCambiado'));   // Entrevistas, Horas y Asistencia se recargan
        } catch (e) {
            alert('No se pudo cambiar Activo / Inactivo: ' + e.message);
        }
        // En ambos casos se redibuja con el valor real que está en la BD
        this.refrescar();
        await this.pintarExpediente(this.expedienteId);
    }
}
