// Los nombres y correos vienen de la base de datos: se escapan antes de pintarlos
const escapar = (texto) => String(texto ?? '')
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

const $ = (id) => document.getElementById(id);

/** "2026-12-08 10:35:00" → "08/12/2026 10:35" (sin fecha → "-") */
function fechaLegible(sql) {
    if (!sql) return '-';
    const [fecha, hora = ''] = String(sql).split(' ');
    const [a, m, d] = fecha.split('-');
    return d ? `${d}/${m}/${a}${hora ? ' ' + hora.slice(0, 5) : ''}` : String(sql);
}

/*
 * Formulario de usuarios. Primero se elige el TIPO:
 *   - Empleado → nombre, apellidos, rol, perfil profesional, teléfono (+ módulos y países si el rol atiende tickets)
 *   - Cliente  → empresa, contacto, teléfono, país, dirección
 * Comunes: correo, estatus y contraseña. Las fechas las genera el sistema y solo se muestran al editar.
 */
export class UserView {
    constructor() {
        this.tableBody = $('users-tbody');
        // Roles que llevan módulos y países (los que atienden tickets). El controlador lo llena desde la base.
        this.rolesConPerfil = new Set(['Consultor']);
    }

    renderUsers(users) {
        if (!this.tableBody) return;
        this.tableBody.innerHTML = '';

        if (users.length === 0) {
            this.tableBody.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:30px;color:#9CA3AF;">No hay usuarios con esos filtros.</td></tr>';
            return;
        }

        users.forEach(user => {
            const tr = document.createElement('tr');
            const esCliente = user.tipo === 'cliente';

            const rolClass = user.rol === 'Administrador' ? 'bg-red' : user.rol === 'Consultor' ? 'bg-blue' : 'bg-gray';
            const estadoClass = user.estado === 'Activo' ? 'badge-status resuelto' : 'badge-status espera';

            const iconEditar = `<svg viewBox="0 0 24 24" width="18" height="18"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04c.39-.39.39-1.02 0-1.41l-2.34-2.34c-.39-.39-1.02-.39-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>`;
            const iconToggle = user.estado === 'Activo'
                ? `<svg viewBox="0 0 24 24" width="18" height="18"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-2 15l-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z"/></svg>`
                : `<svg viewBox="0 0 24 24" width="18" height="18"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zM4 12c0-4.42 3.58-8 8-8 1.85 0 3.55.63 4.9 1.69L5.69 16.9C4.63 15.55 4 13.85 4 12zm8 8c-1.85 0-3.55-.63-4.9-1.69L18.31 7.1C19.37 8.45 20 10.15 20 12c0 4.42-3.58 8-8 8z"/></svg>`;

            // Columna "Perfil / Empresa": el perfil del empleado o la empresa del cliente
            const detalle = esCliente ? user.empresa : user.perfil;

            tr.innerHTML = `
                <td>
                    <div style="font-weight: 600; color: var(--text-dark);">${escapar(user.nombre)}${user.solicitudClave ? ` <span class="badge-clave" title="Solicitó el ${escapar(fechaLegible(user.solicitudClave))}. Edítalo y asígnale una contraseña nueva.">🔑 Pidió nueva contraseña</span>` : ''}</div>
                    <div style="font-size: 0.75rem; color: var(--text-light);">${escapar(user.correo)}${user.telefono ? ' · ' + escapar(user.telefono) : ''}</div>
                </td>
                <td><span class="badge ${rolClass}" style="padding: 4px 10px; border-radius: 12px; font-size: 0.75rem; color: white;">${escapar(esCliente ? 'Cliente' : user.rol)}</span></td>
                <td>${detalle ? escapar(detalle) : '-'}</td>
                <td><span class="${estadoClass}">${escapar(user.estado)}</span></td>
                <td>
                    <div class="action-buttons-group">
                        <button class="btn-icon-action edit-user" data-id="${escapar(user.id)}" title="Editar usuario">${iconEditar}</button>
                        <button class="btn-icon-action toggle-user ${user.estado === 'Activo' ? 'btn-danger-hover' : 'btn-success-hover'}" data-id="${escapar(user.id)}" title="${user.estado === 'Activo' ? 'Desactivar acceso' : 'Activar acceso'}">${iconToggle}</button>
                    </div>
                </td>
            `;
            this.tableBody.appendChild(tr);
        });
    }

    /* ---------- Tipo de usuario ---------- */
    tipoSeleccionado() {
        return document.querySelector('input[name="user-tipo"]:checked')?.value || 'empleado';
    }

    /** Muestra los campos del tipo elegido. `bloquear` impide cambiar el tipo (al editar). */
    mostrarTipo(tipo, bloquear = false) {
        document.querySelectorAll('input[name="user-tipo"]').forEach(r => {
            r.checked = r.value === tipo;
            r.disabled = bloquear;
        });
        $('user-tipo-aviso').hidden = !bloquear;
        $('empleado-fields').style.display = tipo === 'empleado' ? '' : 'none';
        $('cliente-fields').style.display = tipo === 'cliente' ? '' : 'none';
        this.toggleRoleFields(tipo === 'empleado' ? $('user-rol').value : '');
    }

    /** Módulos y países del ERP: solo si el rol del empleado atiende tickets. */
    toggleRoleFields(rol) {
        const campos = $('consultant-fields');
        if (campos) campos.style.display = this.rolesConPerfil.has(rol) ? 'block' : 'none';
    }

    /* ---------- Llenar / leer el formulario ---------- */
    fillUserForm(user) {
        const esCliente = user.tipo === 'cliente';
        $('user-id').value = user.id;
        $('user-email').value = user.correo || '';
        $('user-estado').value = user.estado;

        if (esCliente) {
            $('user-empresa').value = user.empresa || '';
            $('user-contacto').value = user.nombrePila || user.nombre || '';
            $('user-telefono-cliente').value = user.telefono || '';
            $('user-direccion').value = user.direccion || '';
            $('user-pais-solicitante').value = user.paisSolicitante || '';
        } else {
            $('user-name').value = user.nombrePila || user.nombre || '';
            $('user-apellido-paterno').value = user.apellidoPaterno || '';
            $('user-apellido-materno').value = user.apellidoMaterno || '';
            $('user-rol').value = user.rol;
            $('user-perfil').value = user.perfil || '';
            $('user-telefono-empleado').value = user.telefono || '';
            this.marcarChecks('dropdown-modulos', user.modulos || [], 'Seleccionar módulos...');
            this.marcarChecks('dropdown-paises', user.paises || [], 'Seleccionar países...');
        }
        this.mostrarTipo(user.tipo, true);

        // Fechas generadas por el sistema (solo lectura)
        $('user-fecha-creacion').textContent = fechaLegible(user.fechaCreacion);
        $('user-fecha-actualizacion').textContent = user.fechaActualizacion ? fechaLegible(user.fechaActualizacion) : 'Sin cambios desde su creación';
        $('user-fechas').hidden = false;

        // Al editar, la contraseña es opcional
        this.modoContrasena(false);

        // Si pidió recuperar su contraseña, se avisa justo arriba de los campos de contraseña
        const aviso = $('user-aviso-clave');
        if (aviso) {
            aviso.hidden = !user.solicitudClave;
            aviso.innerHTML = user.solicitudClave
                ? `🔑 <strong>Este usuario olvidó su contraseña</strong> (lo solicitó el ${escapar(fechaLegible(user.solicitudClave))}).
                   Escribe una contraseña nueva, guarda y compártesela por un medio seguro. La solicitud se marcará como atendida.`
                : '';
        }
    }

    leerFormulario() {
        const v = (id) => ($(id)?.value || '').trim();
        const checks = (id) => [...document.querySelectorAll(`#${id} .items input[type="checkbox"]:checked`)]
            .map(cb => cb.value).filter(x => x !== 'Todos');
        const tipo = this.tipoSeleccionado();
        const comunes = {
            tipo,
            correo: v('user-email'),
            estado: v('user-estado') || 'Activo',
            password: $('user-password').value,
            confirmacion: $('user-password-confirm').value,
        };
        if (tipo === 'cliente') {
            return {
                ...comunes,
                empresa: v('user-empresa'),
                contacto: v('user-contacto'),
                telefono: v('user-telefono-cliente'),
                direccion: v('user-direccion'),
                paisSolicitante: v('user-pais-solicitante'),
            };
        }
        const rol = v('user-rol');
        const atiendeTickets = this.rolesConPerfil.has(rol);
        return {
            ...comunes,
            nombre: v('user-name'),
            apellidoPaterno: v('user-apellido-paterno'),
            apellidoMaterno: v('user-apellido-materno'),
            rol,
            perfil: v('user-perfil'),
            telefono: v('user-telefono-empleado'),
            modulos: atiendeTickets ? checks('dropdown-modulos') : [],
            paises: atiendeTickets ? checks('dropdown-paises') : [],
        };
    }

    clearForm() {
        $('user-form').reset();
        $('user-id').value = '';
        $('user-rol').selectedIndex = 0;
        this.marcarChecks('dropdown-modulos', [], 'Seleccionar módulos...');
        this.marcarChecks('dropdown-paises', [], 'Seleccionar países...');
        $('user-fechas').hidden = true;
        if ($('user-aviso-clave')) $('user-aviso-clave').hidden = true;
        this.mostrarTipo('empleado', false);
        this.modoContrasena(true);
    }

    /* ---------- Ayudas ---------- */
    modoContrasena(obligatoria) {
        const texto = obligatoria ? '' : 'Dejar en blanco para no cambiar';
        $('user-password').value = '';
        $('user-password-confirm').value = '';
        $('user-password').placeholder = texto || 'Mínimo 8 caracteres';
        $('user-password-confirm').placeholder = texto;
        $('label-user-password').textContent = obligatoria ? 'Contraseña *' : 'Nueva contraseña';
        $('label-user-password-confirm').textContent = obligatoria ? 'Confirmar contraseña *' : 'Confirmar nueva contraseña';
    }

    marcarChecks(idDropdown, valores, textoVacio) {
        document.querySelectorAll(`#${idDropdown} .items input[type="checkbox"]`).forEach(cb => {
            cb.checked = cb.classList.contains('check-todos') ? false : valores.includes(cb.value);
        });
        const anchor = document.querySelector(`#${idDropdown} .anchor`);
        if (anchor) anchor.textContent = valores.length > 0 ? valores.join(', ') : textoVacio;
    }
}
