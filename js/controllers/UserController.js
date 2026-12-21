import { UserModel } from '../models/UserModel.js';
import { UserView } from '../views/UserView.js';
import { avisarDuplicado, quitarAviso } from '../avisoDuplicado.js';

export class UserController {
    constructor() {
        this.model = new UserModel();
        this.view = new UserView();
        this.editingId = null;
        
        this.init();
    }

    async init() {
        // Los usuarios y los roles vienen de la base de datos
        try {
            await this.model.cargar();
        } catch (error) {
            alert('No se pudieron cargar los usuarios: ' + error.message);
        }
        await this.cargarCatalogos();

        this.renderTable();

        const btnNew = document.getElementById('btn-nuevo-usuario');
        if (btnNew) btnNew.addEventListener('click', () => this.openModal());

        // Tipo de usuario (empleado / cliente) y rol: muestran u ocultan los campos que corresponden
        document.querySelectorAll('input[name="user-tipo"]').forEach(radio => {
            radio.addEventListener('change', () => this.view.mostrarTipo(this.view.tipoSeleccionado()));
        });
        const selectRol = document.getElementById('user-rol');
        if (selectRol) {
            // Al elegir el rol se marcan sus módulos; después se pueden agregar o quitar
            selectRol.addEventListener('change', (e) => this.view.marcarAccesos(this.model.modulosDeRol(e.target.value)));
        }
        document.getElementById('user-accesos')?.addEventListener('change', () => this.view.actualizarAccesos());

        const form = document.getElementById('user-form');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                this.saveUser();
            });
        }

        const btnClose = document.getElementById('btn-cerrar-modal-user');
        const btnCancel = document.getElementById('btn-cancelar-modal-user');
        if (btnClose) btnClose.addEventListener('click', () => this.closeModal());
        if (btnCancel) btnCancel.addEventListener('click', () => this.closeModal());

        const tableBody = document.getElementById('users-tbody');
        if (tableBody) {
            tableBody.addEventListener('click', (e) => {
                const btnEdit = e.target.closest('.edit-user');
                const btnToggle = e.target.closest('.toggle-user');

                if (btnEdit) {
                    const id = btnEdit.getAttribute('data-id');
                    this.openModal(id);
                }

                if (btnToggle) {
                    const id = btnToggle.getAttribute('data-id');
                    this.toggleStatus(id);
                }
            });
        }

        // ✅ NUEVO: Escuchadores para los filtros de búsqueda y rol
        const inputBuscar = document.getElementById('filter-user-text');
        const selectFiltroRol = document.getElementById('filter-user-role');

        if (inputBuscar) {
            inputBuscar.addEventListener('input', () => this.renderTable());
        }
        if (selectFiltroRol) {
            selectFiltroRol.addEventListener('change', () => this.renderTable());
        }

        // ✅ Cerrar desplegables SOLO si el clic es fuera de un desplegable
        document.addEventListener('click', (e) => {
            if (!e.target.closest('.dropdown-check-list')) {
                document.querySelectorAll('.dropdown-check-list .items').forEach(list => {
                    list.classList.remove('visible');
                });
            }
        });
    }

    // ✅ NUEVA FUNCIÓN: Pide los catálogos al modelo y los dibuja
    async cargarCatalogos() {
        try {
            const catalogos = await this.model.obtenerCatalogos();
            this.renderizarCheckboxes('dropdown-modulos', catalogos.modulos);
            this.renderizarCheckboxes('dropdown-paises', catalogos.paises);
            this.llenarRoles();
            this.llenarPaisSolicitante(catalogos.paises);
            // Perfiles sugeridos (se puede escribir otro): los de quienes atienden tickets
            const lista = document.getElementById('lista-perfiles');
            if (lista) lista.innerHTML = (catalogos.perfiles || []).map(p => `<option value="${String(p).replace(/"/g, '&quot;')}">`).join('');
        } catch (error) {
            console.error("Error al cargar catálogos:", error);
        }
    }

    // Los roles de los empleados salen de la tabla `roles` (se pueden crear roles nuevos sin tocar el código).
    // Los clientes no tienen rol: se eligen con el tipo de usuario "Cliente".
    llenarRoles() {
        const nombres = this.model.roles().map(r => r.nombre);

        // Casillas de "Módulos de la intranet" y qué módulos da cada rol
        this.view.modulosDeRol = (nombre) => this.model.modulosDeRol(nombre);
        this.view.pintarModulos(this.model.modulosIntranet());

        const selectRol = document.getElementById('user-rol');
        if (selectRol) {
            selectRol.innerHTML = '<option value="" disabled selected>Selecciona un rol...</option>';
            nombres.forEach(nombre => selectRol.add(new Option(nombre, nombre)));
        }

        // En el filtro de la tabla, los clientes aparecen como "Clientes" (su rol interno es "Solicitante")
        const filtroRol = document.getElementById('filter-user-role');
        if (filtroRol) {
            filtroRol.innerHTML = '';
            filtroRol.add(new Option('Todos los roles', 'Todos los roles'));
            nombres.forEach(nombre => filtroRol.add(new Option(nombre, nombre)));
            filtroRol.add(new Option('Clientes', this.model.rolCliente()));
        }
    }

    llenarPaisSolicitante(paises) {
        const select = document.getElementById('user-pais-solicitante');
        if (!select) return;
        select.innerHTML = '';
        select.add(new Option('Sin especificar', ''));
        paises.forEach(pais => select.add(new Option(pais, pais)));
    }
    renderizarCheckboxes(containerId, opciones) {
        const container = document.getElementById(containerId);
        if (!container) return;
        
        const items = container.querySelector('.items');
        if (!items) return;

        items.innerHTML = ''; // Limpiamos

        // 1. Opción "Todos"
        const liTodos = document.createElement('li');
        liTodos.innerHTML = `<label><input type="checkbox" value="Todos" class="check-todos"> <strong>Todos</strong></label>`;
        items.appendChild(liTodos);

        // 2. Opciones
        opciones.forEach(opcion => {
            const li = document.createElement('li');
            li.innerHTML = `<label><input type="checkbox" value="${opcion}"> ${opcion}</label>`;
            items.appendChild(li);
        });

        // 3. Inicializamos la lógica del dropdown
        this.setupDropdown(containerId);
    }

    // ✅ Función auxiliar para manejar los desplegables de checkboxes
    setupDropdown(containerId) {
        const container = document.getElementById(containerId);
        if (!container) return;
        
        const anchor = container.querySelector('.anchor');
        const items = container.querySelector('.items');
        if (!anchor || !items) return;

        // 1. Abrir/cerrar el menú
        anchor.addEventListener('click', (e) => {
            e.stopPropagation();
            // Cerrar otros menús
            document.querySelectorAll('.dropdown-check-list .items').forEach(list => {
                if (list !== items) list.classList.remove('visible');
            });
            items.classList.toggle('visible');
        });

        // 2. Evitar que al hacer clic dentro del menú se cierre (incluyendo checkboxes)
        items.addEventListener('click', (e) => {
            e.stopPropagation(); 
        });

        // 3. Lógica de selección
        const checkboxes = items.querySelectorAll('input[type="checkbox"]');
        const checkboxTodos = items.querySelector('.check-todos');
        const checkboxesIndividuales = Array.from(checkboxes).filter(cb => !cb.classList.contains('check-todos'));

        // Función para actualizar el texto
        const updateAnchorText = () => {
            const seleccionados = checkboxesIndividuales.filter(c => c.checked);
            
            if (seleccionados.length === 0) {
                anchor.textContent = 'Seleccionar...';
            } else if (checkboxTodos && checkboxTodos.checked) {
                anchor.textContent = 'Todos';
            } else if (seleccionados.length > 2) { 
                anchor.textContent = `${seleccionados.length} seleccionados`;
            } else {
                anchor.textContent = seleccionados.map(c => c.value).join(', ');
            }
        };

        // Evento para el checkbox "Todos"
        if (checkboxTodos) {
            checkboxTodos.addEventListener('click', () => {
                setTimeout(() => {
                    checkboxesIndividuales.forEach(cb => cb.checked = checkboxTodos.checked);
                    updateAnchorText();
                }, 0);
            });
        }

        // Evento para checkboxes individuales
        checkboxesIndividuales.forEach(cb => {
            cb.addEventListener('click', () => {
                setTimeout(() => {
                    if (checkboxTodos) {
                        const todosMarcados = checkboxesIndividuales.every(c => c.checked);
                        checkboxTodos.checked = todosMarcados;
                    }
                    updateAnchorText();
                }, 0);
            });
        });

        // Inicializar el texto
        updateAnchorText();
    }

    // ✅ MODIFICADO: Ahora aplica los filtros antes de renderizar
    renderTable() {
        let users = this.model.getAllUsers();

        // Capturar los valores de los filtros
        const filtroTexto = document.getElementById('filter-user-text')?.value.toLowerCase().trim() || '';
        const filtroRol = document.getElementById('filter-user-role')?.value || 'Todos los roles';

        // Aplicar filtros
        users = users.filter(user => {
            // 1. Filtro por Nombre o Correo
            const coincideTexto = filtroTexto === '' || 
                user.nombre.toLowerCase().includes(filtroTexto) || 
                (user.correo && user.correo.toLowerCase().includes(filtroTexto)) ||
                (user.empresa && user.empresa.toLowerCase().includes(filtroTexto));

            // 2. Filtro por Rol
            const coincideRol = filtroRol === 'Todos los roles' || user.rol === filtroRol;

            return coincideTexto && coincideRol;
        });

        this.view.renderUsers(users);
    }

    openModal(userId = null) {
        this.view.clearForm();
        const modal = document.getElementById('user-modal');
        const title = document.getElementById('modal-user-title');

        if (userId) {
            this.editingId = userId;
            title.textContent = 'Editar Usuario';
            const user = this.model.getUserById(userId);
            if (user) {
                this.view.fillUserForm(user);
            }
        } else {
            this.editingId = null;
            title.textContent = 'Nuevo Usuario';
        }

        if (modal) modal.classList.add('active');
    }

    closeModal() {
        const modal = document.getElementById('user-modal');
        if (modal) modal.classList.remove('active');
        quitarAviso(modal);
        this.editingId = null;
    }

    /** Revisa lo obligatorio antes de enviar (el servidor vuelve a validar todo). Devuelve el mensaje o null. */
    validar(d) {
        if (d.tipo === 'cliente') {
            if (!d.empresa) return 'Escribe el nombre de la empresa.';
            if (!d.contacto) return 'Escribe el nombre del contacto.';
        } else {
            if (!d.nombre) return 'Escribe el nombre del empleado.';
            if (!d.apellidoPaterno) return 'El apellido paterno es obligatorio.';
            if (!d.rol) return 'Selecciona el rol del empleado.';
            if (d.accesos.length === 0) return 'Marca al menos un módulo: sin módulos no podría entrar a la intranet.';
        }
        if (!d.correo || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(d.correo)) return 'Escribe un correo electrónico válido.';
        if (d.telefono && !/^\+?[0-9 ()\-.]{7,20}$/.test(d.telefono)) return 'El teléfono solo puede tener números, espacios, +, - y paréntesis (7 a 20 caracteres).';
        if (!this.editingId && !d.password) return 'La contraseña es obligatoria para un usuario nuevo.';
        if (d.password && d.password.length < 8) return 'La contraseña debe tener al menos 8 caracteres.';
        if ((d.password || d.confirmacion) && d.password !== d.confirmacion) return 'Las contraseñas no coinciden.';
        return null;
    }

    /** forzar = eligió "Guardar de todos modos" en el aviso de registro duplicado. */
    async saveUser(forzar = false) {
        const datos = this.view.leerFormulario();
        const error = this.validar(datos);
        if (error) {
            alert('❌ ' + error);
            return;
        }
        const { confirmacion, ...envio } = datos;   // la confirmación no viaja al servidor
        if (forzar) envio.guardarDuplicado = true;
        const modal = document.getElementById('user-modal');
        quitarAviso(modal);

        const boton = document.getElementById('btn-guardar-usuario');
        if (boton) boton.disabled = true;   // evita guardar dos veces con un doble clic
        try {
            await this.model.guardar({ id: this.editingId || '', ...envio });
        } catch (error) {
            if (!avisarDuplicado(modal, error, () => this.saveUser(true))) alert('❌ ' + error.message);
            return;
        } finally {
            if (boton) boton.disabled = false;
        }

        alert(this.editingId ? '✅ Usuario actualizado exitosamente.' : '✅ ¡Usuario creado exitosamente!');
        this.renderTable();
        this.closeModal();
    }

    async toggleStatus(id) {
        if (!this.model.getUserById(id)) return;
        if (!confirm('¿Estás seguro de cambiar el estado de este usuario?')) return;

        // Las protecciones (no desactivarte a ti mismo, no quedarte sin administradores) las aplica el servidor
        try {
            await this.model.toggleStatus(id);
        } catch (error) {
            alert('⛔ ' + error.message);
            return;
        }
        this.renderTable();
    }
}