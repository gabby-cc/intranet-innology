import { CatalogoView, CATALOGOS } from '../views/CatalogoView.js';

export class CatalogoController {
    /**
     * @param catalogos    CatalogoModel (el mismo que usan las demás pantallas)
     * @param alActualizar función que se llama cuando cambia algún catálogo, para que
     *                     Clientes y Alianzas vuelvan a llenar sus desplegables
     */
    constructor({ catalogos, alActualizar = () => {} }) {
        this.model = catalogos;
        this.view = new CatalogoView();
        this.alActualizar = alActualizar;
        this.clave = 'giros';
        this.editandoId = null;

        const v = this.view;
        v.alElegirCatalogo((clave) => { this.clave = clave; this.render(); });
        v.alBuscar(() => this.render());
        v.alClicNueva(() => { this.editandoId = null; v.abrirModal(this.clave, this.model.soportaCartera); });
        v.alClicTabla((accion, id) => this.accion(accion, id));
        v.alGuardar(() => this.guardar());
        v.alCerrarModal(() => this.cerrarModal());
        this.render();
    }

    render() {
        const texto = this.view.textoBusqueda();
        const opciones = this.model.todos(this.clave).filter((o) => !texto || o.nombre.toLowerCase().includes(texto));
        this.view.renderMenu(this.clave, this.model.datos);
        this.view.renderCatalogo(this.clave, opciones, this.model.soportaCartera);
    }

    opcion(id) {
        return this.model.todos(this.clave).find((o) => o.id === Number(id));
    }

    async accion(accion, id) {
        const o = this.opcion(id);
        if (!o) return;
        if (accion === 'editar') {
            this.editandoId = id;
            this.view.abrirModal(this.clave, this.model.soportaCartera, o);
            return;
        }
        if (accion === 'activo') {
            if (o.activo && o.en_uso > 0 &&
                !confirm(`"${o.nombre}" está en uso en ${o.en_uso} registro(s).\n\nSeguirán conservándola, pero ya no aparecerá para registros nuevos. ¿Desactivarla?`)) return;
            try {
                await this.model.cambiarActivo(this.clave, id, !o.activo);
                this.cambio();
            } catch (e) {
                alert('No se pudo cambiar el estado: ' + e.message);
            }
        }
    }

    async guardar() {
        const d = this.view.leerFormulario();
        if (!d.nombre) { alert('El nombre es obligatorio.'); return; }
        if (this.view.hayCarteraElegible() && !d.aplica_clientes && !d.aplica_alianzas) {
            alert('Selecciona al menos una cartera (Clientes o Alianzas).');
            return;
        }
        this.view.bloquearGuardar(true);
        try {
            if (this.editandoId) await this.model.actualizar(this.clave, this.editandoId, d);
            else await this.model.crear(this.clave, d);
            this.cerrarModal();
            this.cambio();
        } catch (e) {
            alert('No se pudo guardar: ' + e.message);
        } finally {
            this.view.bloquearGuardar(false);
        }
    }

    cerrarModal() {
        this.view.cerrarModal();
        this.editandoId = null;
    }

    cambio() {
        this.render();
        this.alActualizar();
    }
}

export { CATALOGOS };
