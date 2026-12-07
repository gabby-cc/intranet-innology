import { EntrevistaModel } from '../models/EntrevistaModel.js';
import { EntrevistaView } from '../views/EntrevistaView.js';

export class EntrevistaController {
    constructor({ obtenerCandidatos }) {
        this.model = new EntrevistaModel();
        this.view = new EntrevistaView();
        this.obtenerCandidatos = typeof obtenerCandidatos === 'function'
            ? obtenerCandidatos
            : () => [];

        this.mes = new Date();
        this.editandoId = null;
        this.expedienteActual = null; 

        // 🔥 EXPONEMOS LA FUNCIÓN AL HTML 🔥
        window.cambiarMesRH = (delta) => {
            this.mes = new Date(this.mes.getFullYear(), this.mes.getMonth() + Number(delta), 1);
            this.refrescar();
        };

        this.conectarEventos();
        
        // Forzamos el primer dibujado inmediato
        this.refrescar(); 
        
        this.cargar();
    }

    conectarEventos() {
        const v = this.view;

        v.alClicNueva(() => this.nueva());
        v.alCambiarMes((delta) => {
            this.mes = new Date(this.mes.getFullYear(), this.mes.getMonth() + Number(delta), 1);
            this.refrescar();
        });

        v.alClicCalendario((accion, datos) => {
            if (!datos) return;
            if (accion === 'editar' && datos.id) {
                this.editar(datos.id);
            } else if (accion === 'nueva') {
                this.nueva({ fecha: datos.fecha || null });
            }
        });

        v.alCambiarFiltros(() => {
            this.view.renderTabla(this.model.filtrar(this.view.obtenerFiltros()));
        });

        v.alClicTabla((accion, datos) => {
            if (!datos) return;
            if (accion === 'editar' && datos.id) {
                this.editar(datos.id);
            } else if (accion === 'estatus' && datos.id) {
                this.cambiarEstatus(datos.id, datos.estatus);
            }
        });

        v.alClicPaneles((accion, datos) => {
            if (!datos) return;
            if (accion === 'programar') {
                this.nueva({ tipo: datos.tipo || 'Trainee', candidatoId: datos.candidatoId || null });
            } else if (accion === 'editar' && datos.id) {
                this.editar(datos.id);
            }
        });

        v.alCerrarModal(() => this.cerrarModal());
        v.alGuardar(() => this.guardar());
        v.alCambiarTipo((tipo) => {
            v.llenarCandidatos(this.obtenerCandidatos(tipo));
        });
    }

    async cargar() {
        try {
            await this.model.cargar();
        } catch (error) {
            console.warn("Error de PHP detectado, pero el calendario ya está dibujado.");
            this.view.mostrarError(error?.message || 'Error al cargar entrevistas');
        } finally {
            this.refrescar();
        }
    }

    refrescar() {
        // Solo dibujamos si la vista principal está visible o si es la primera carga
        this.view.renderCalendario(this.mes, (fecha) => this.model.delDia(fecha));
        this.view.renderTabla(this.model.filtrar(this.view.obtenerFiltros()));
        this.pintarExpediente();
    }

    moverMes(delta) {
        this.mes = new Date(this.mes.getFullYear(), this.mes.getMonth() + Number(delta), 1);
        this.refrescar();
    }

    mostrarVista() {
        this.refrescar();
    }    

    mostrarEnExpediente(tipo, id) {
        this.expedienteActual = { tipo, id: Number(id) };
        this.pintarExpediente();
    }

    pintarExpediente() {
        if (!this.expedienteActual) return;
        const { tipo, id } = this.expedienteActual;
        this.view.renderPanel(tipo, id, this.model.deCandidato(tipo, id));
    }

    nueva({ fecha = null, tipo = 'Trainee', candidatoId = null } = {}) {
        this.editandoId = null;
        const candidatos = this.obtenerCandidatos(tipo) || [];
        this.view.abrirModalNueva({ fecha, tipo, candidatos, candidatoId });
    }

    editar(id) {
        const entrevista = this.model.obtener(id);
        if (!entrevista) return;
        this.editandoId = entrevista.id;
        this.view.abrirModalEditar(entrevista);
    }

    cerrarModal() {
        this.view.cerrarModal();
        this.editandoId = null;
    }

    validar(d) {
        if (!this.editandoId && !d.candidato_id) return 'Por favor selecciona un candidato.';
        if (!d.fecha) return 'La fecha es obligatoria.';
        if (!d.hora) return 'La hora es obligatoria.';
        if (d.modalidad === 'Online' && d.enlace && !/^https?:\/\//i.test(d.enlace)) {
            return 'El enlace debe empezar con http:// o https://';
        }
        return null;
    }

    obtenerNombreCandidato(tipo, candidatoId, fallbackId = null) {
        const existentes = this.model.obtener(fallbackId);
        if (existentes?.candidato_nombre) return existentes.candidato_nombre;

        const lista = this.obtenerCandidatos(tipo) || [];
        const encontrado = lista.find((c) => Number(c.id) === Number(candidatoId));
        return encontrado?.nombre || 'un candidato';
    }

    async guardar() {
        const datos = this.view.leerFormulario();
        const error = this.validar(datos);
        if (error) {
            alert(error);
            return;
        }

        const esEdicion = Boolean(this.editandoId);
        const idEditando = this.editandoId;
        const nombreCandidato = this.obtenerNombreCandidato(datos.tipo, datos.candidato_id, idEditando);

        this.view.bloquearGuardar(true);
        try {
            if (esEdicion) {
                await this.model.actualizar(idEditando, datos);
            } else {
                await this.model.crear(datos);
            }

            this.cerrarModal();
            this.refrescar();

            window.dispatchEvent(new CustomEvent('rhAccion', {
                detail: {
                    mensaje: `Se ha ${esEdicion ? 'actualizado' : 'creado'} una entrevista con ${nombreCandidato}.`,
                    tipo: 'entrevista',
                },
            }));
        } catch (e) {
            alert('No se pudo guardar: ' + (e?.message || e));
        } finally {
            this.view.bloquearGuardar(false);
        }
    }

    async cambiarEstatus(id, estatus) {
        try {
            await this.model.cambiarEstatus(id, estatus);
            this.refrescar();

            window.dispatchEvent(new CustomEvent('rhAccion', {
                detail: {
                    mensaje: `Se ha cambiado el estado de una entrevista a: ${estatus}.`,
                    tipo: 'entrevista',
                },
            }));
        } catch (e) {
            alert('No se pudo cambiar el estado: ' + (e?.message || e));
        }
    }
}