import './bootstrap';

import Alpine from 'alpinejs';

window.Alpine = Alpine;

// Campo datetime-local com o deslocamento do navegador naquela data: "2027-01-01T11:00-03:00".
window.withTimezone = (local) => {
    if (!local) {
        return '';
    }

    const offset = -new Date(local).getTimezoneOffset();
    const pad = (n) => String(Math.trunc(Math.abs(n))).padStart(2, '0');

    return `${local}${offset < 0 ? '-' : '+'}${pad(offset / 60)}:${pad(offset % 60)}`;
};

window.localDateTime = (iso) => new Date(iso).toLocaleString('pt-BR', {
    day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
});

Alpine.start();
