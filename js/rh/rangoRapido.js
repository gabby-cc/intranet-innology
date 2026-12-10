import { lunesDe, diasDeSemana } from './models/AsistenciaJcfModel.js';

/*
 * Pantalla "Registro de Horas": pestañas (Trainees / JCF) y botones rápidos de fechas
 * (Hoy, Esta semana, Semana anterior, Todo). Los botones solo llenan los filtros Desde / Hasta.
 */

function rangoDe(nombre) {
    const hoy = new Date();
    if (nombre === 'hoy') {
        const f = hoy.toLocaleDateString('en-CA');
        return [f, f];
    }
    if (nombre === 'semana' || nombre === 'semana-anterior') {
        const lunes = lunesDe(hoy);
        if (nombre === 'semana-anterior') lunes.setDate(lunes.getDate() - 7);
        const dias = diasDeSemana(lunes);
        return [dias[0], dias[6]];
    }
    return ['', ''];   // todo
}

export function conectarPantallaHoras() {
    document.querySelectorAll('.horas-tab').forEach((tab) => tab.addEventListener('click', () => {
        document.querySelectorAll('.horas-tab').forEach((t) => t.classList.toggle('active', t === tab));
        ['trainees', 'jcf'].forEach((n) => {
            const panel = document.getElementById('horas-panel-' + n);
            if (panel) panel.style.display = n === tab.dataset.horasTab ? '' : 'none';
        });
    }));

    document.addEventListener('click', (e) => {
        const boton = e.target.closest('.rango-rapido [data-rango]');
        if (!boton) return;
        const grupo = boton.closest('.rango-rapido');
        const barra = grupo.closest('.table-filters');
        // En las pantallas los campos tienen id; en los expedientes se buscan dentro de su propia barra
        const campo = (id, filtro) => (id ? document.getElementById(id) : barra?.querySelector(`[data-filtro="${filtro}"]`));
        const desde = campo(grupo.dataset.rangoDesde, 'desde');
        const hasta = campo(grupo.dataset.rangoHasta, 'hasta');
        if (!desde || !hasta) return;

        [desde.value, hasta.value] = rangoDe(boton.dataset.rango);
        hasta.dispatchEvent(new Event('change', { bubbles: true }));
    });
}
