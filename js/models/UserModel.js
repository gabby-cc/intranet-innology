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

    /** Aviso rápido antes de enviar; el servidor es quien valida de verdad (empleados y clientes a la vez). */
    checkEmailExists(correo, excluirId = null) {
        const buscado = String(correo).trim().toLowerCase();
        return estado.usuarios.some(u => u.id !== excluirId && String(u.correo).toLowerCase() === buscado);
    }

    roles() {
        return estado.roles;
    }

    rolCliente() {
        return estado.rolCliente;
    }

    /** Roles que atienden tickets (tienen el módulo Tickets): son los que llevan perfil, módulos y países. */
    rolesConPerfil() {
        return estado.roles.filter(r => r.modulos.includes('Tickets')).map(r => r.nombre);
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
