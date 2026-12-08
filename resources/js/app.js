import Alpine from 'alpinejs';

const validScore = (value) => /^[1-5](?:\.[0-9])?$/.test(String(value)) && Number(value) <= 5;

Alpine.data('academicGrid', () => ({
    busy: false,
    form: null,
    scale: {},
    init() {
        this.form = this.$el;
        this.scale = JSON.parse(this.form.dataset.scale || '{}');
    },
    validScore,
    performance(value) {
        if (!validScore(value)) return ['—', 'muted'];
        const score = Number(value);
        if (score >= (this.scale.superior ?? 4.6)) return ['Superior', 'blue'];
        if (score >= (this.scale.high ?? 4)) return ['Alto', 'green'];
        if (score >= (this.scale.basic ?? 3)) return ['Básico', 'amber'];
        return ['Bajo', 'red'];
    },
    async save(row = null) {
        if (this.busy) return;
        const selected = row ? [row] : [...this.form.querySelectorAll('[data-row][data-dirty="true"]')];
        if (!selected.length) {
            this.$dispatch('notice', { message: 'No hay cambios pendientes.' });
            return;
        }
        const reason = this.form.elements.reason;
        if (reason && !reason.value.trim()) {
            this.$dispatch('notice', { message: 'Escribe el motivo de la corrección.', error: true });
            reason.focus();
            return;
        }
        const rows = {};
        for (const item of selected) {
            const fields = [...item.querySelectorAll('[data-field]')];
            const score = fields[0];
            if (!validScore(score.value) || fields.some((field) => !field.checkValidity())) {
                this.$dispatch('notice', { message: 'Revisa la nota y las fallas de las filas editadas.', error: true });
                (validScore(score.value) ? fields.find((field) => !field.checkValidity()) : score)?.focus();
                return;
            }
            rows[item.dataset.row] = {
                ...Object.fromEntries(fields.map((field) => [field.dataset.field, field.value])),
                revision: Number(item.dataset.revision),
            };
        }

        this.busy = true;
        try {
            const response = await fetch(this.form.dataset.url, {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({ rows, reason: reason?.value.trim() || null }),
            });
            const result = await response.json();
            if (!response.ok) {
                if (response.status === 409) throw new Error(result.message);
                const validation = Object.values(result.errors ?? {}).flat()[0];
                throw new Error(validation ?? (response.status === 403 ? 'No tienes permiso o el período ya está cerrado.' : 'No se guardaron los cambios. Verifica tu sesión.'));
            }
            for (const item of selected) {
                const matches = [...item.querySelectorAll('[data-field]')].every((field) => field.value === rows[item.dataset.row][field.dataset.field]);
                item.dataset.revision = result.revisions[item.dataset.row];
                if (matches) delete item.dataset.dirty;
            }
            this.$dispatch('notice', { message: result.message });
        } catch (error) {
            this.$dispatch('notice', { message: error instanceof SyntaxError ? 'La sesión pudo expirar. Recarga la página para continuar.' : error.message, error: true });
        } finally {
            this.busy = false;
        }
    },
}));

Alpine.data('promotionSelection', () => ({
    packageDestinations(event) {
        const destinations = {};
        for (const [key, value] of [...event.formData.entries()]) {
            const match = /^groups\[(\d+)\]$/.exec(key);
            if (match) {
                event.formData.delete(key);
                if (value) destinations[match[1]] = value;
            }
        }
        event.formData.set('selection_payload', JSON.stringify(destinations));
    },
}));

window.Alpine = Alpine;
Alpine.start();
