import { EntrevistaModel } from '../models/EntrevistaModel.js';
import { EntrevistaView, hoyISO } from '../views/EntrevistaView.js';
import { avisarCorreo, confirmarReenvio } from '../../invitacionCorreo.js';

const POR_PAGINA = 6;
const aISO = (d) => d.toLocaleDateString('en-CA');

export class EntrevistaController {
    /**
     * @param obtenerCandidatos función (tipo) => [{ id, nombre }] con los Trainees o JCF registrados
     */
    constructor({ obtenerCandidatos }) {
        this.model = new EntrevistaModel();
        this.view = new EntrevistaView();
        this.obtenerCandidatos = obtenerCandidatos;
        this.opciones = { responsables: [], usuario_id: 0, direccion: '' };

        // Correo de un candidato: el de su expediente o, si no tiene, el último que se usó para invitarlo
        this.view.correoDe = (tipo, id) => this.obtenerCandidatos(tipo, id).find((c) => c.id === Number(id))?.correo
            || this.model.deCandidato(tipo, id).find((e) => e.correo_invitado)?.correo_invitado || '';

        this.mes = new Date();
        this.pagina = 1;
        this.editandoId = null;
        this.detalleId = null;
        this.expedienteActual = null;   // { tipo, id } del expediente que está abierto

        this.conectarEventos();
        this.cargar();
    }

    conectarEventos() {
        const v = this.view;

        v.alClicNueva(() => this.nueva());
        v.alCambiarMes((delta) => this.moverMes(delta));
        v.alClicCalendario((accion, datos) => {
            if (accion === 'ver') this.verDetalle(datos.id);
            else this.nueva({ fecha: datos.fecha });
        });
        v.alCambiarFiltros(() => { this.pagina = 1; this.pintar(); });
        v.alLimpiarFiltros(() => { v.limpiarFiltros(); this.pagina = 1; this.pintar(); });
        v.alClicTabla((id) => this.verDetalle(id));
        v.alClicPaneles((accion, datos) => {
            if (accion === 'programar') this.nueva({ tipo: datos.tipo, candidatoId: datos.candidatoId });
            else if (accion === 'editar') this.editar(datos.id);
        });
        v.alCerrarModal(() => this.cerrarModal());
        v.alCerrarDetalle(() => v.cerrarDetalle());
        v.alAccionDetalle({
            editar: () => this.editarDesdeDetalle(),
            realizada: () => this.cambiarEstatus('Realizada'),
            cancelar: () => this.cambiarEstatus('Cancelada'),
            correo: () => this.enviarCorreo(),
        });
        v.alGuardar(() => this.guardar());
        v.alCambiarTipo((tipo) => { v.llenarCandidatos(this.obtenerCandidatos(tipo)); v.inv.ponerContacto(); });
    }

    async cargar() {
        try {
            await this.model.cargar();
            this.refrescar();
            this.opciones = await this.model.opciones();
            this.view.inv.direccion = this.opciones.direccion;
        } catch (error) {
            this.view.mostrarError(error.message);
            this.view.renderCalendario(this.mes, () => []);
        }
    }

    refrescar() {
        this.pintar();
        this.pintarExpediente();
    }

    /* ---------- Calendario + listado ---------- */
    pintar() {
        const { desde: fDesde, hasta: fHasta, ...filtrosBase } = this.view.obtenerFiltros();

        // El calendario usa los filtros, pero no el rango de fechas
        const paraCalendario = this.model.filtrar(filtrosBase);
        this.view.renderCalendario(this.mes, (fecha) => paraCalendario.filter((e) => e.fecha === fecha));

        // El listado sí aplica el rango Del–al
        const filtradas = this.model.filtrar({ ...filtrosBase, desde: fDesde, hasta: fHasta });
        const hayRango = Boolean(fDesde || fHasta);
        const modo = this.view.valorListado();
        const hoy = hoyISO();
        const y = this.mes.getFullYear();
        const m = this.mes.getMonth();
        const inicioMes = aISO(new Date(y, m, 1));
        const finMes = aISO(new Date(y, m + 1, 0));

        let lista = filtradas.filter((e) => {
            // Si hay un rango de fechas, manda el rango y no el "periodo que se muestra"
            if (modo === 'periodo') return hayRango || (e.fecha >= inicioMes && e.fecha <= finMes);
            if (modo === 'proximas') return e.fecha >= hoy && e.estatus === 'Programada';
            return true;
        });
        lista = [...lista].sort((a, b) => `${a.fecha} ${a.hora}`.localeCompare(`${b.fecha} ${b.hora}`));

        const totalPaginas = Math.max(1, Math.ceil(lista.length / POR_PAGINA));
        if (this.pagina > totalPaginas) this.pagina = totalPaginas;
        const ini = (this.pagina - 1) * POR_PAGINA;
        this.view.renderTabla(lista.slice(ini, ini + POR_PAGINA));
        this.view.renderPaginacion(
            { pagina: this.pagina, totalPaginas, desde: lista.length ? ini + 1 : 0, hasta: Math.min(ini + POR_PAGINA, lista.length), total: lista.length },
            (p) => { this.pagina = p; this.pintar(); }
        );
    }

    moverMes(delta) {
        this.mes = new Date(this.mes.getFullYear(), this.mes.getMonth() + delta, 1);
        this.pagina = 1;
        this.pintar();
    }

    /* ---------- Expedientes (los llaman TraineeController y JcfController) ---------- */
    mostrarEnExpediente(tipo, id) {
        this.expedienteActual = { tipo, id: Number(id) };
        this.pintarExpediente();
    }

    pintarExpediente() {
        if (!this.expedienteActual) return;
        const { tipo, id } = this.expedienteActual;
        this.view.renderPanel(tipo, id, this.model.deCandidato(tipo, id));
    }

    /* ---------- Detalle y estados ---------- */
    verDetalle(id) {
        const e = this.model.obtener(id);
        if (!e) return;
        this.detalleId = e.id;
        this.view.abrirDetalle(e);
    }

    editarDesdeDetalle() {
        const id = this.detalleId;
        this.view.cerrarDetalle();
        this.editar(id);
    }

    async cambiarEstatus(estatus) {
        const e = this.model.obtener(this.detalleId);
        if (!e) return;
        if (estatus === 'Cancelada' && !confirm(`¿Cancelar la entrevista de ${e.candidato_nombre}?${e.envio ? '\n\nSi ya se le había invitado, se le avisará por correo.' : ''}`)) return;
        try {
            const { correo } = await this.model.cambiarEstatus(e.id, estatus);
            this.refrescar();
            this.verDetalle(e.id);   // se vuelve a mostrar con el estado actualizado
            avisarCorreo(correo);
        } catch (err) {
            alert('No se pudo cambiar el estado: ' + err.message);
        }
    }

    // Botón "Enviar / Reenviar correo" del detalle
    async enviarCorreo() {
        const e = this.model.obtener(this.detalleId);
        if (!e || !confirmarReenvio(e.envio)) return;
        const boton = document.getElementById('btn-entrevista-correo');
        boton.disabled = true;
        boton.textContent = 'Enviando…';
        try {
            const { correo } = await this.model.enviarCorreo(e.id);
            avisarCorreo(correo, { guardado: false });
        } catch (err) {
            alert('No se pudo enviar el correo: ' + err.message);
        } finally {
            boton.disabled = false;
            this.verDetalle(e.id);
        }
    }

    /* ---------- Modal de captura ---------- */
    nueva({ fecha = null, tipo = 'Trainee', candidatoId = null } = {}) {
        this.editandoId = null;
        this.view.llenarResponsables(this.opciones.responsables, { id: this.opciones.usuario_id, nombre: 'Yo' });
        // Solo candidatos activos; si se programa desde el expediente de un inactivo, ese también se incluye
        this.view.abrirModalNueva({ fecha, tipo, candidatos: this.obtenerCandidatos(tipo, candidatoId), candidatoId });
    }

    editar(id) {
        const entrevista = this.model.obtener(id);
        if (!entrevista) return;
        this.editandoId = entrevista.id;
        this.view.llenarResponsables(this.opciones.responsables, { id: entrevista.responsable_id, nombre: entrevista.responsable || 'Responsable actual' });
        this.view.abrirModalEditar(entrevista);
    }

    cerrarModal() {
        this.view.cerrarModal();
        this.editandoId = null;
    }

    validar(d) {
        if (!this.editandoId && !d.candidato_id) return 'Por favor selecciona un candidato.';
        if (!d.fecha) return 'La fecha es obligatoria.';

        // Fechas pasadas: solo se permite conservar la fecha original de una entrevista que ya existe
        const original = this.editandoId ? this.model.obtener(this.editandoId)?.fecha : null;
        if (d.fecha !== original && d.fecha < hoyISO()) {
            return 'No se pueden programar entrevistas en fechas pasadas. Elige hoy o una fecha posterior.';
        }

        if (!d.hora) return 'La hora es obligatoria.';
        if (d.modalidad === 'Online' && d.enlace && !/^https?:\/\//i.test(d.enlace)) {
            return 'El enlace debe empezar con https://';
        }
        return this.view.inv.validar(d, {
            presencial: d.modalidad === 'Presencial',
            enlace: d.enlace,
            vigente: d.estatus === 'Programada' && d.fecha >= hoyISO(),
        });
    }

    async guardar() {
        const datos = this.view.leerFormulario();
        const error = this.validar(datos);
        if (error) { alert(error); return; }

        this.view.bloquearGuardar(true);
        try {
            const { correo } = this.editandoId
                ? await this.model.actualizar(this.editandoId, datos)
                : await this.model.crear(datos);
            this.cerrarModal();
            avisarCorreo(correo);

            // Se muestra el mes de la entrevista guardada
            const [anio, mes] = datos.fecha.split('-').map(Number);
            this.mes = new Date(anio, mes - 1, 1);
            this.pagina = 1;
            this.refrescar();
        } catch (e) {
            alert('No se pudo guardar: ' + e.message);
        } finally {
            this.view.bloquearGuardar(false);
        }
    }
}