import { api } from '../api.js';

/* Catálogos comerciales (giros, países, ERP, redes, estados, intentos...) */
export class CatalogoModel {
    constructor() {
        this.datos = { giros: [], tipos_alianza: [], paises: [], erp: [], redes: [], status: [], intentos: [], meta: {} };
    }

    async cargar() {
        this.datos = await api('catalogos.php');
        return this.datos;
    }

    // ¿La base de datos ya separa las opciones por cartera (columnas aplica_clientes / aplica_alianzas)?
    get soportaCartera() {
        return Boolean(this.datos.meta?.cartera_por_opcion);
    }

    /* Opciones activas para los formularios. cartera = 'clientes' | 'alianzas' (opcional):
       deja solo las que aplican a esa cartera. */
    activos(nombre, cartera = null) {
        return (this.datos[nombre] || []).filter((o) => {
            if (o.activo !== 1) return false;
            return !cartera || o['aplica_' + cartera] !== 0;
        });
    }

    // Todas (para los filtros, así un registro viejo con opción desactivada se sigue pudiendo filtrar)
    todos(nombre) {
        return this.datos[nombre] || [];
    }

    /* ---------- Administración (solo Administrador) ---------- */
    async crear(catalogo, datos) {
        await api('catalogos.php', { method: 'POST', body: { accion: 'crear', catalogo, ...datos } });
        await this.cargar();
    }

    async actualizar(catalogo, id, datos) {
        await api('catalogos.php', { method: 'POST', body: { accion: 'actualizar', catalogo, id, ...datos } });
        await this.cargar();
    }

    async cambiarActivo(catalogo, id, activo) {
        await api('catalogos.php', { method: 'POST', body: { accion: 'cambiar_activo', catalogo, id, activo: activo ? 1 : 0 } });
        await this.cargar();
    }
}
