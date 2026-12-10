import { ReunionModel } from '../models/ReunionModel.js';
import { CalendarioView } from '../views/CalendarioView.js';
import { lunesDe } from '../views/CalendarioView.js';
import { hoyISO, isoDe, fechaDeISO } from '../views/util.js';
import { avisarCorreo, confirmarReenvio } from '../../invitacionCorreo.js';

const POR_PAGINA = 6;

export class CalendarioController {
    /** @param sesion { id, esAdmin, ... } usuario que usa el panel */
    constructor({ sesion }) {
        this.model = new ReunionModel();
        this.view = new CalendarioView();
        this.sesion = sesion;

        this.vista = 'mes';                 // 'mes' | 'semana' | 'dia'
        this.ref = fechaDeISO(hoyISO());    // fecha que se está mostrando
        this.pagina = 1;
        this.editandoId = null;
        this.detalleId = null;

        this.conectarEventos();
        this.cargar();
    }

    conectarEventos() {
        const v = this.view;
        v.alCambiarFiltros(() => { this.pagina = 1; this.render(); });
        v.alLimpiarFiltros(() => { v.limpiarFiltros(); this.pagina = 1; this.render(); });
        v.alNavegar((dir) => this.navegar(dir));
        v.alClicCalendario((id) => this.verDetalle(id), (fecha) => this.abrirFormulario(null, fecha));
        v.alClicTabla((id) => this.verDetalle(id));
        v.alClicNueva(() => this.abrirFormulario(null));
        v.alCambiarTipo(() => { this.cargarEmpresas(); this.ponerContacto(); });
        v.alCambiarEmpresa(() => this.ponerContacto());
        v.alCambiarModalidad(() => v.mostrarLiga());
        v.alGuardar(() => this.guardar());
        v.alCerrarModal(() => this.cerrarModal());
        v.alCerrarDetalle(() => v.cerrarDetalle());
        v.alAccionDetalle({
            editar: () => this.editarDesdeDetalle(),
            realizada: () => this.cambiarEstatus('Realizada'),
            cancelar: () => this.cambiarEstatus('Cancelada'),
            correo: () => this.enviarCorreo(),
        });
    }

    async cargar() {
        try {
            await Promise.all([this.model.cargar(), this.model.cargarOpciones()]);
            this.view.llenarOpciones(this.model.opciones);
            this.render();
        } catch (e) {
            this.view.mostrarError(e.message);
        }
    }

    /* ---------- Periodo mostrado ---------- */
    navegar(dir) {
        if (dir === 'hoy') { this.ref = fechaDeISO(hoyISO()); }
        else {
            const s = dir === 'next' ? 1 : -1;
            const r = this.ref;
            if (this.vista === 'mes') this.ref = new Date(r.getFullYear(), r.getMonth() + s, 1);
            else this.ref = new Date(r.getFullYear(), r.getMonth(), r.getDate() + s * (this.vista === 'semana' ? 7 : 1));
        }
        this.pagina = 1;
        this.render();
    }

    rango() {
        const r = this.ref;
        if (this.vista === 'mes') {
            return [isoDe(new Date(r.getFullYear(), r.getMonth(), 1)), isoDe(new Date(r.getFullYear(), r.getMonth() + 1, 0))];
        }
        if (this.vista === 'semana') {
            const ini = lunesDe(r); const fin = new Date(ini); fin.setDate(fin.getDate() + 6);
            return [isoDe(ini), isoDe(fin)];
        }
        return [isoDe(r), isoDe(r)];
    }

    /* ---------- Pintar ---------- */
    render() {
        const { desde: fDesde, hasta: fHasta, ...filtrosModelo } = this.view.obtenerFiltros();
        const porFiltros = this.model.filtrar(filtrosModelo);   // el calendario no usa el rango de fechas
        this.view.renderCalendario(this.vista, this.ref, porFiltros, hoyISO());

        // El rango Del–al solo afecta al listado
        let filtradas = porFiltros;
        if (fDesde) filtradas = filtradas.filter((r) => r.fecha >= fDesde);
        if (fHasta) filtradas = filtradas.filter((r) => r.fecha <= fHasta);
        const hayRango = Boolean(fDesde || fHasta);

        const modo = this.view.valorListado();
        const hoy = hoyISO();
        const [desde, hasta] = this.rango();
        let lista = filtradas.filter((r) => {
            // Si hay un rango de fechas, manda el rango y no el "periodo que se muestra"
            if (modo === 'periodo') return hayRango || (r.fecha >= desde && r.fecha <= hasta);
            if (modo === 'proximas') return r.fecha >= hoy && ['Programada', 'Reprogramada'].includes(r.estatus);
            return true;
        });
        lista = [...lista].sort((a, b) => `${a.fecha} ${a.hora_inicio}`.localeCompare(`${b.fecha} ${b.hora_inicio}`));

        const totalPaginas = Math.max(1, Math.ceil(lista.length / POR_PAGINA));
        if (this.pagina > totalPaginas) this.pagina = totalPaginas;
        const ini = (this.pagina - 1) * POR_PAGINA;
        this.view.renderTabla(lista.slice(ini, ini + POR_PAGINA));
        this.view.renderPaginacion(
            { pagina: this.pagina, totalPaginas, desde: lista.length ? ini + 1 : 0, hasta: Math.min(ini + POR_PAGINA, lista.length), total: lista.length },
            (p) => { this.pagina = p; this.render(); }
        );
    }

    /* ---------- Formulario ---------- */
    empresasDelTipo(tipo) {
        return tipo === 'alianza' ? this.model.opciones.alianzas : this.model.opciones.clientes;
    }

    cargarEmpresas(seleccionada = '') {
        const tipo = this.view.campos.tipo_cartera.value;
        this.view.llenarEmpresas(tipo ? this.empresasDelTipo(tipo) : [], seleccionada);
    }

    // Al elegir la empresa se propone su contacto: el de la cartera o, si falta, el de la última reunión con ella
    ponerContacto() {
        const { tipo_cartera, id_empresa } = this.view.campos;
        const id = Number(id_empresa.value);
        const empresa = id ? this.empresasDelTipo(tipo_cartera.value).find((e) => e.id === id) : null;
        const clave = tipo_cartera.value === 'alianza' ? 'id_cartera_alianza' : 'id_cartera_cliente';
        const previa = [...this.model.lista].reverse().find((r) => id && r[clave] === id && r.correo_invitado);
        this.view.inv.ponerContacto({
            nombre: empresa?.contacto || previa?.nombre_invitado || '',
            correo: empresa?.correo || previa?.correo_invitado || '',
        });
    }

        async abrirFormulario(reunion, fecha = null) {
        try {
            await this.model.cargarOpciones();      // por si se registraron empresas nuevas
            this.view.llenarOpciones(this.model.opciones);
        } catch (e) {
            alert('No se pudieron cargar las empresas: ' + e.message);
            return;
        }
        this.editandoId = reunion ? reunion.id : null;
        this.editandoId = reunion ? reunion.id : null;
        let inicial = fecha || (this.vista === 'dia' ? isoDe(this.ref) : hoyISO());
        if (!reunion && inicial < hoyISO()) inicial = hoyISO();
        this.view.abrirModal(reunion, {
            fecha: inicial,
            id_usuario_responsable: this.sesion.id ?? '',
            tipo_cartera: 'cliente',
        });
        this.cargarEmpresas(reunion ? (reunion.id_cartera_cliente ?? reunion.id_cartera_alianza) : '');
        // Reunión anterior a esta función (sin datos de invitado): se propone el contacto de la empresa
        if (reunion && !reunion.correo_invitado && !reunion.nombre_invitado) this.ponerContacto();
    }

    cerrarModal() {
        this.view.cerrarModal();
        this.editandoId = null;
    }

    validar(d) {
        if (!d.titulo) return 'El título de la reunión es obligatorio.';
        if (!d.tipo_cartera) return 'Selecciona si la reunión es de Cliente o de Alianza.';
        if (!d.id_empresa) return 'Selecciona la empresa.';
        if (!d.fecha) return 'La fecha es obligatoria.';
        const original = this.editandoId ? this.model.obtener(this.editandoId)?.fecha : null;
        if (d.fecha !== original && d.fecha < hoyISO()) {
            return 'No se pueden programar reuniones en fechas pasadas. Elige hoy o una fecha posterior.';
        }
        if (!d.hora_inicio) return 'La hora de inicio es obligatoria.';
        if (d.hora_fin && d.hora_fin <= d.hora_inicio) return 'La hora de finalización debe ser posterior a la de inicio.';
        if (!d.id_usuario_responsable) return 'Selecciona un responsable.';
        return this.view.inv.validar(d, {
            presencial: d.modalidad === 'Presencial',
            enlace: d.liga_meet,
            vigente: ['Programada', 'Reprogramada'].includes(d.estatus) && d.fecha >= hoyISO(),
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
            this.ref = fechaDeISO(datos.fecha);     // se muestra el periodo de la reunión guardada
            this.pagina = 1;
            this.render();
        } catch (e) {
            alert('No se pudo guardar: ' + e.message);
        } finally {
            this.view.bloquearGuardar(false);
        }
    }

    /* ---------- Detalle y estados ---------- */
    verDetalle(id) {
        const r = this.model.obtener(id);
        if (!r) return;
        this.detalleId = id;
        this.view.abrirDetalle(r);
    }

    editarDesdeDetalle() {
        const r = this.model.obtener(this.detalleId);
        if (!r) return;
        this.view.cerrarDetalle();
        this.abrirFormulario(r);
    }

    async cambiarEstatus(estatus) {
        const r = this.model.obtener(this.detalleId);
        if (!r) return;
        if (estatus === 'Cancelada' && !confirm(`¿Cancelar la reunión "${r.titulo}"?${r.envio ? '\n\nSi ya se había invitado a la persona, se le avisará por correo.' : ''}`)) return;
        try {
            const { correo } = await this.model.cambiarEstatus(r.id, estatus);
            this.render();
            this.verDetalle(r.id);
            avisarCorreo(correo);
        } catch (e) {
            alert('No se pudo actualizar el estado: ' + e.message);
        }
    }

    // Botón "Enviar / Reenviar correo" del detalle
    async enviarCorreo() {
        const r = this.model.obtener(this.detalleId);
        if (!r || !confirmarReenvio(r.envio)) return;
        const boton = document.getElementById('btn-reunion-correo');
        boton.disabled = true;
        boton.textContent = 'Enviando…';
        try {
            const { correo } = await this.model.enviarCorreo(r.id);
            avisarCorreo(correo, { guardado: false });
        } catch (e) {
            alert('No se pudo enviar el correo: ' + e.message);
        } finally {
            boton.disabled = false;
            this.verDetalle(r.id);
        }
    }

    /* Lo usa el Inicio (tarjetas y notificaciones) para abrir el detalle de una reunión */
    async abrirReunion(id) {
        try {
            await this.model.cargar();   // por si cambió desde la última vez
            this.render();
            this.verDetalle(id);
        } catch (e) {
            alert('No se pudo abrir la reunión: ' + e.message);
        }
    }
}
