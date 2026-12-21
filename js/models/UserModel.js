import { api } from '../usuarios/api.js';

/**
 * Los usuarios viven en la base de datos (empleados y clientes), no en el navegador.
 *
 * Igual que TicketModel: una copia en memoria COMPARTIDA por todas las instancias (varias pantallas hacen
 * `new UserModel()`), lecturas síncronas y acciones de escritura asíncronas contra php/usuarios/.
 *
 * Lo que devuelve el servidor depende de quién pregunta:
 *   - administración → todos los usuarios, con sus datos completos, y los catálogos del formulario
 *   - los demás      → un directorio de cuentas activas (para elegir participantes de una reunión)
 *
 * El id de cada usuario es compuesto: "E-12" (empleado 12) o "C-5" (cliente 5).
 */

const estado = {
    usuarios: [],
    roles: [],            // [{ id, nombre, descripcion, modulos: ['Tickets', ...] }]  (solo administración)
    paises: [],
    perfiles: [],
    modulosErp: [],
    modulosIntranet: [],  // los que se pueden marcar en "Módulos de la intranet"
    rolCliente: 'Solicitante'
};

function ordenar() {
    estado.usuarios.sort((a, b) => a.nombre.localeCompare(b.nombre, 'es', { sensitivity: 'base' }));
}

function guardarEnCopia(usuario) {
    const indice = estado.usuarios.findIndex(u => u.id === usuario.id);
    if (indice >= 0) {
        estado.usuarios[indice] = usuario;
    } else {
        estado.usuarios.push(usuario);
    }
    ordenar();
}

export class UserModel {

    /* ---------- lectura (síncrona, sobre la copia en memoria) ---------- */

    getAllUsers() {
        return estado.usuarios;
    }

    getUserById(id) {
        return estado.usuarios.find(u => u.id === id);
    }

    roles() {
        return estado.roles;
    }

    rolCliente() {
        return estado.rolCliente;
    }

    modulosIntranet() {
        return estado.modulosIntranet;
    }

    /** Módulos que concede un rol (por nombre). */
    modulosDeRol(nombre) {
        return estado.roles.find(r => r.nombre === nombre)?.modulos || [];
    }

    /* ---------- sincronización con el servidor ---------- */

    async cargar() {
        const data = await api('listar.php');
        estado.usuarios = data.usuarios || [];
        if (data.roles) {
            estado.roles = data.roles;
            estado.paises = data.paises || [];
            estado.perfiles = data.perfiles || [];
            estado.modulosErp = data.modulosErp || [];
            estado.modulosIntranet = data.modulosIntranet || [];
            estado.rolCliente = data.rolCliente || 'Solicitante';
        }
        ordenar();
        return estado.usuarios;
    }

    /** Catálogos para los desplegables del formulario. */
    async obtenerCatalogos() {
        return { modulos: estado.modulosErp, paises: estado.paises, perfiles: estado.perfiles };
    }

    /* ---------- acciones (lanzan Error si el servidor las rechaza) ---------- */

    /** Crea (sin id) o edita (con id) un usuario. */
    async guardar(datos) {
        const data = await api('guardar.php', { method: 'POST', body: datos });
        guardarEnCopia(data.usuario);
        return data.usuario;
    }

    async toggleStatus(id) {
        const data = await api('estado.php', { method: 'POST', body: { id } });
        guardarEnCopia(data.usuario);
        return data.usuario;
    }
}
