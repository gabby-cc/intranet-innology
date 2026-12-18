import { esc } from './servidor.js';

/*
 * Advertencia de registro duplicado dentro de un formulario (modal). El servidor la detecta (php/_duplicados.php) y
 * los api.js la pasan en error.duplicado = { nombre, coincide: ['teléfono', ...], permitir }.
 */

/** Quita la advertencia del formulario, si la hay. */
export function quitarAviso(modal) {
    modal?.querySelector('.aviso-duplicado')?.remove();
}

/**
 * Si el error es por un registro repetido, muestra la advertencia encima de los botones del formulario.
 * @param alGuardarDeTodosModos se llama con el botón "Guardar de todos modos" (solo aparece si el servidor lo permite)
 * @returns true si la mostró; false si el error es otro
 */
export function avisarDuplicado(modal, error, alGuardarDeTodosModos) {
    const dup = error?.duplicado;
    const pie = modal?.querySelector('.modal-footer');
    if (!dup || !pie) return false;

    quitarAviso(modal);
    const aviso = document.createElement('div');
    aviso.className = 'aviso-duplicado';
    aviso.setAttribute('role', 'alert');
    const coincide = (dup.coincide || []).join(' y ');
    aviso.innerHTML = `
        <div class="aviso-duplicado__texto">
            <strong>⚠️ ${esc(error.message)}</strong>
            <span>${coincide ? `Coincide: ${esc(coincide)}. ` : ''}${dup.permitir ? 'No se ha guardado.' : 'No se puede repetir: usa otro.'}</span>
        </div>
        ${dup.permitir ? '<button type="button" class="btn-secondary">Guardar de todos modos</button>' : ''}`;
    aviso.querySelector('button')?.addEventListener('click', alGuardarDeTodosModos);
    pie.before(aviso);

    // Si cambian algún dato, la advertencia ya no aplica: se vuelve a revisar al guardar
    modal.addEventListener('input', () => quitarAviso(modal), { once: true });
    return true;
}
