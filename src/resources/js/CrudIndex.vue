<script setup>
import axios from "axios";
import { icon } from "@fortawesome/fontawesome-svg-core";
import { computed, h, nextTick, onBeforeUnmount, onMounted, ref } from "vue";

const props = defineProps({
    schemaUrl: { type: String, required: true },
    csrfToken: { type: String, required: true },
    loadingLabel: { type: String, required: true },
    errorLabel: { type: String, required: true },
    retryLabel: { type: String, required: true },
});

// "muted" is a prop and not a class on purpose: a class does not fall through to the root of a
// functional component in every Vue build (it does not under @vue/compat).
const CrudIcon = ({ name, muted, size }) => h("span", {
    "aria-hidden": "true",
    class: ["flex-shrink-0", muted ? "opacity-25" : null],
    style: size ? { fontSize: size } : null,
    innerHTML: icon({ prefix: "fas", iconName: name }, { classes: ["fa-fw"] })?.html.join(""),
});

const schema = ref(null);
const rows = ref([]);
const total = ref(0);
const filtered = ref(0);
const page = ref(1);
const order = ref([]);
const filters = ref([]);
const drafts = ref([]);
const filterOpen = ref(false);
const filterToggle = ref(null);
const filterPanel = ref(null);
const loading = ref(true);
const failed = ref(false);
let nextFilterId = 0;
let draw = 0;
let request;

const labels = computed(() => schema.value?.labels ?? {});
const pageSize = computed(() => schema.value?.perPage || 50);
const pageCount = computed(() => pageSize.value < 0 ? 1 : Math.max(1, Math.ceil(filtered.value / pageSize.value)));
const canFilter = computed(() => schema.value?.showSearch && schema.value.columns.length > 0);
const hasActions = computed(() => schema.value?.editUrl || schema.value?.deleteUrl || schema.value?.extraButtons.length);
const sort = computed(() => order.value[0]);
const pageButtons = computed(() => {
    const last = pageCount.value;
    const current = page.value;
    if (last <= 5) return Array.from({ length: last }, (_, index) => index + 1);

    const firstMiddle = Math.max(2, Math.min(current - 1, last - 3));
    const lastMiddle = firstMiddle + 2;
    return [
        1,
        ...(firstMiddle > 2 ? ["before"] : []),
        firstMiddle, firstMiddle + 1, lastMiddle,
        ...(lastMiddle < last - 1 ? ["after"] : []),
        last,
    ];
});
const info = computed(() => {
    const start = pageSize.value < 0 ? 0 : (page.value - 1) * pageSize.value;
    const template = (filtered.value ? labels.value.sInfo : labels.value.sInfoEmpty) ?? "";
    const suffix = filtered.value !== total.value ? " " + labels.value.sInfoFiltered : "";
    const format = new Intl.NumberFormat(schema.value?.locale);
    const numbers = { _START_: start + 1, _END_: start + rows.value.length, _TOTAL_: filtered.value, _MAX_: total.value };
    return (template + suffix).replace(/_START_|_END_|_TOTAL_|_MAX_/g, key => format.format(numbers[key]));
});
const paginationActions = computed(() => [
    { icon: "angles-left", label: labels.value.sFirst, page: 1, before: true, disabled: page.value <= 1 },
    { icon: "angle-left", label: labels.value.sPrevious, page: page.value - 1, before: true, disabled: page.value <= 1 },
    { icon: "angle-right", label: labels.value.sNext, page: page.value + 1, before: false, disabled: page.value >= pageCount.value },
    { icon: "angles-right", label: labels.value.sLast, page: pageCount.value, before: false, disabled: page.value >= pageCount.value },
]);

function columnAt(index) {
    return schema.value.columns.find(column => column.index === Number(index));
}

function validFilters(value) {
    if (!Array.isArray(value) || !canFilter.value) return [];
    return value.flatMap(filter => {
        const column = filter && columnAt(filter.column);
        return column && typeof filter.value === "string" && filter.value.trim()
            ? [{ column: column.index, value: filter.value.trim() }]
            : [];
    });
}

function setDrafts(value) {
    drafts.value = value.map(filter => ({ ...filter, id: nextFilterId++ }));
    if (!drafts.value.length && canFilter.value) addDraft();
}

function addDraft(focus = false) {
    drafts.value.push({ id: nextFilterId++, column: schema.value.columns[0].index, value: "" });
    if (focus) nextTick(() => filterPanel.value?.querySelector(".crud-condition:last-child input")?.focus());
}

function applyFilters() {
    filters.value = validFilters(drafts.value);
    setDrafts(filters.value);
    filterOpen.value = false;
    filterToggle.value?.focus();
    goTo(1);
}

function removeFilter(index) {
    filters.value.splice(index, 1);
    setDrafts(filters.value);
    nextTick(() => {
        const chips = filterToggle.value?.closest(".crud-filters").querySelectorAll(".crud-filter-chip");
        (chips?.[Math.min(index, chips.length - 1)] ?? filterToggle.value)?.focus();
    });
    goTo(1);
}

function clearFilters() {
    filters.value = [];
    setDrafts([]);
    filterToggle.value?.focus();
    goTo(1);
}

function stateKey() {
    const url = new URL(props.schemaUrl, window.location.href);
    return "csgt-crud:" + url.pathname + url.search;
}

function defaultOrder() {
    return schema.value.order.length ? schema.value.order :
        schema.value.columns.slice(0, 1).map(column => ({ column: column.index, dir: "asc" }));
}

function restoreState() {
    order.value = defaultOrder();
    if (schema.value.stateSave) {
        try {
            const saved = JSON.parse(window.localStorage.getItem(stateKey()));
            if (saved) {
                page.value = Number.isSafeInteger(saved.page) && saved.page > 0 ? saved.page : 1;
                filters.value = validFilters(saved.filters);
                const savedOrder = Array.isArray(saved.order) ? saved.order.filter(entry =>
                    entry && columnAt(entry.column) && ["asc", "desc"].includes(entry.dir)) : [];
                if (savedOrder.length) order.value = savedOrder;
            }
        } catch {
            // The listing also works when browser storage is unavailable.
        }
    }
    setDrafts(filters.value);
}

function saveState() {
    if (!schema.value.stateSave) return;
    try {
        window.localStorage.setItem(stateKey(), JSON.stringify({
            page: page.value, order: order.value, filters: filters.value,
        }));
    } catch {
        // Keep the current view usable when browser storage is unavailable.
    }
}

function startRequest() {
    request?.abort();
    request = new AbortController();
    loading.value = true;
    failed.value = false;
    return request;
}

async function loadSchema() {
    const current = startRequest();
    try {
        // The schema lives at the page's own URL. On back/forward the browser may answer from its
        // cache with the HTML page, and an XHR can inherit that, so this uses fetch with
        // cache "no-store" and checks the answer.
        const response = await fetch(props.schemaUrl, {
            headers: { Accept: "application/vnd.csgt.crud-index+json", "X-Requested-With": "XMLHttpRequest" },
            cache: "no-store",
            credentials: "same-origin",
            signal: current.signal,
        });
        if (current.signal.aborted) return;
        if (!response.ok) throw new Error("Schema request failed with status " + response.status);
        const data = await response.json();
        if (!Array.isArray(data?.columns)) throw new Error("Unexpected schema response");
        schema.value = data;
        restoreState();
    } catch (error) {
        if (!current.signal.aborted) {
            console.error("csgt/crud: the listing schema could not be loaded.", error);
            schema.value = null;
            failed.value = true;
            loading.value = false;
        }
        return;
    }
    await loadRows();
}

async function loadRows() {
    const current = startRequest();
    try {
        const { data } = await axios.post(schema.value.dataUrl, {
            draw: ++draw,
            start: pageSize.value < 0 ? 0 : (page.value - 1) * pageSize.value,
            length: pageSize.value,
            order: order.value,
            filters: filters.value,
        }, {
            headers: { Accept: "application/json", "X-CSRF-TOKEN": props.csrfToken },
            signal: current.signal,
        });
        if (current.signal.aborted) return;
        rows.value = data.data;
        total.value = data.recordsTotal;
        filtered.value = data.recordsFiltered;
        if (page.value > pageCount.value) {
            goTo(pageCount.value);
            return;
        }
        saveState();
    } catch {
        if (!current.signal.aborted) failed.value = true;
    } finally {
        if (!current.signal.aborted) loading.value = false;
    }
}

function goTo(number) {
    page.value = number;
    loadRows();
}

function sortBy(column) {
    const direction = Number(sort.value?.column) === column && sort.value.dir === "asc" ? "desc" : "asc";
    order.value = [{ column, dir: direction }];
    goTo(1);
}

function rowUrl(template, id) {
    return template.replace("{id}", encodeURIComponent(id));
}

function customUrl(action, id) {
    const template = action.url.includes("{id}") ? action.url : action.url + "{id}";
    const url = new URL(rowUrl(template, id), window.location.href);
    for (const [key, value] of new URLSearchParams(schema.value.queryString)) {
        url.searchParams.append(key, value);
    }
    return safeUrl(url.href);
}

function safeUrl(value) {
    try {
        const url = new URL(value, window.location.href);
        return ["http:", "https:"].includes(url.protocol) ? value : null;
    } catch {
        return null;
    }
}

function cellUrl(column, value) {
    const path = ["image", "file"].includes(column.type) ? column.filepath + value : value;
    return value ? safeUrl(path) : null;
}

function cellText(column, value) {
    if (value == null) return "";
    if (column.type === "numeric" && Number.isFinite(Number(value))) {
        const digits = Math.min(20, Math.max(0, Number(column.decimals) || 0));
        return new Intl.NumberFormat(schema.value.locale, {
            minimumFractionDigits: digits,
            maximumFractionDigits: digits,
        }).format(Number(value));
    }
    if (column.type === "time") return String(value).slice(0, 5);
    if (!["date", "datetime"].includes(column.type)) return value;

    const raw = String(value).replace(" ", "T");
    const date = new Date(!column.utc && raw.includes("T") && !/(Z|[+-]\d{2}:?\d{2})$/.test(raw) ? raw + "Z" : raw);
    if (Number.isNaN(date.getTime())) return value;
    const parts = new Intl.DateTimeFormat("en-GB", {
        day: "2-digit", month: "2-digit", year: "numeric",
        ...(column.type === "datetime" ? { hour: "2-digit", minute: "2-digit", hourCycle: "h23" } : {}),
        ...(column.type === "date" || !column.utc ? { timeZone: "UTC" } : {}),
    }).formatToParts(date);
    const fields = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
    const day = [fields.day, fields.month, fields.year].join("-");
    return column.type === "date" ? day : day + " " + fields.hour + ":" + fields.minute;
}

function confirmAction(event, message) {
    if (!window.confirm(message)) event.preventDefault();
}

onMounted(loadSchema);
onBeforeUnmount(() => request?.abort());
</script>

<template>
    <div class="card">
        <div class="card-body" :aria-busy="loading">
            <div v-if="!schema && loading" role="status">{{ loadingLabel }}</div>
            <div v-if="failed" class="alert alert-danger d-flex align-items-center justify-content-between gap-2" role="alert">
                {{ errorLabel }}
                <button type="button" class="btn btn-sm btn-outline-danger" @click="schema ? loadRows() : loadSchema()">
                    {{ retryLabel }}
                </button>
            </div>

            <template v-if="schema">
                <div v-if="canFilter || schema.createUrl || schema.extraActions.length"
                    class="d-flex flex-wrap align-items-start gap-2 mb-3">
                    <div v-if="canFilter" class="crud-filters border rounded-3 bg-body-tertiary p-2"
                        :class="{ 'crud-filters-open': filterOpen }">
                        <div class="d-flex flex-wrap align-items-center gap-1">
                            <button ref="filterToggle" type="button" class="btn btn-sm btn-outline-secondary"
                                :aria-expanded="filterOpen" aria-controls="crud-vue-filters" @click="filterOpen = !filterOpen">
                                <CrudIcon name="filter" /> {{ labels.filtros }}
                                <span v-if="filters.length" class="badge bg-secondary mx-1">{{ filters.length }}</span>
                                <CrudIcon :name="filterOpen ? 'chevron-up' : 'chevron-down'" />
                            </button>
                            <button v-for="(filter, index) in filters" :key="index" type="button"
                                class="crud-filter-chip btn btn-sm btn-light border rounded-pill text-break mw-100"
                                :aria-label="labels.quitarfiltro + ': ' + columnAt(filter.column).label + ': ' + filter.value"
                                @click="removeFilter(index)">
                                {{ columnAt(filter.column).label }}: {{ filter.value }} <CrudIcon name="xmark" />
                            </button>
                            <button v-if="filters.length" type="button" class="btn btn-sm btn-light"
                                :aria-label="labels.limpiarfiltros" :title="labels.limpiarfiltros" @click="clearFilters">
                                <CrudIcon name="rotate-left" />
                            </button>
                        </div>

                        <form v-show="filterOpen" id="crud-vue-filters" ref="filterPanel"
                            class="border-top pt-2 mt-2" @submit.prevent="applyFilters"
                            @keydown.esc.stop.prevent="filterOpen = false; filterToggle?.focus()">
                            <div class="d-grid gap-1">
                                <div v-for="(filter, index) in drafts" :key="filter.id" class="crud-condition row g-1 align-items-center">
                                    <label class="col-sm-5">
                                        <span class="visually-hidden">{{ labels.campofiltro }}</span>
                                        <select v-model="filter.column" class="form-select form-select-sm">
                                            <option v-for="column in schema.columns" :key="column.index" :value="column.index">{{ column.label }}</option>
                                        </select>
                                    </label>
                                    <label class="col">
                                        <span class="visually-hidden">{{ labels.valorfiltro }}</span>
                                        <input v-model="filter.value" :type="columnAt(filter.column).type === 'date' ? 'date' : 'text'"
                                            :placeholder="labels.valorfiltro" class="form-control form-control-sm">
                                    </label>
                                    <div class="col-auto">
                                        <button type="button" class="btn btn-sm btn-light" :disabled="drafts.length === 1"
                                            :aria-label="labels.quitarfiltro" :title="labels.quitarfiltro" @click="drafts.splice(index, 1)">
                                            <CrudIcon name="xmark" />
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <div class="d-flex align-items-center justify-content-between gap-2 mt-2">
                                <button type="button" class="btn btn-sm btn-light border"
                                    :aria-label="labels.agregarfiltro" :title="labels.agregarfiltro" @click="addDraft(true)">
                                    <CrudIcon name="plus" />
                                </button>
                                <button type="submit" class="btn btn-sm btn-outline-secondary">
                                    <CrudIcon name="check" /> {{ labels.aplicarfiltros }}
                                </button>
                            </div>
                        </form>
                    </div>

                    <div v-if="schema.createUrl || schema.extraActions.length" class="d-flex flex-wrap justify-content-end gap-2 ms-auto">
                        <a v-for="(action, index) in schema.extraActions" :key="index" class="btn btn-sm btn-outline-secondary"
                            :href="safeUrl(action.url)" :target="action.target || null" rel="noopener">{{ action.title }}</a>
                        <a v-if="schema.createUrl" class="btn btn-sm btn-dark" :href="schema.createUrl">
                            <CrudIcon name="plus" /> {{ labels.agregar }}
                        </a>
                    </div>
                </div>

                <div :class="{ 'table-responsive': schema.responsive }">
                    <table class="table table-sm table-striped table-hover align-middle mb-0" :aria-label="schema.title">
                        <thead>
                            <tr>
                                <th v-for="column in schema.columns" :key="column.index" scope="col" :class="column.class"
                                    :aria-sort="Number(sort?.column) === column.index ? (sort.dir === 'desc' ? 'descending' : 'ascending') : null">
                                    <button type="button" class="btn btn-sm p-0 border-0 text-body fw-semibold text-start d-inline-flex align-items-baseline gap-1"
                                        @click="sortBy(column.index)">
                                        <span>{{ column.label }}</span>
                                        <CrudIcon
                                            :name="Number(sort?.column) === column.index ? (sort.dir === 'desc' ? 'sort-down' : 'sort-up') : 'sort'"
                                            :muted="Number(sort?.column) !== column.index"
                                            size="0.75em"
                                        />
                                    </button>
                                </th>
                                <th v-if="hasActions" scope="col" class="text-end">
                                    <span class="visually-hidden">{{ labels.acciones }}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="loading || (!failed && !rows.length)">
                                <td class="text-center text-muted py-3" :colspan="schema.columns.length + (hasActions ? 1 : 0)">
                                    {{ loading ? labels.sProcessing : labels.sZeroRecords }}
                                </td>
                            </tr>
                            <tr v-for="row in loading || failed ? [] : rows" :key="row.DT_RowId">
                                <td v-for="column in schema.columns" :key="column.index" :class="column.class">
                                    <template v-if="column.type === 'bool' && row[column.index] != null">
                                        <span :class="Number(row[column.index]) ? 'text-success' : 'text-danger'"
                                            role="img" :aria-label="Number(row[column.index]) ? labels.activo : labels.inactivo"
                                            :title="Number(row[column.index]) ? labels.activo : labels.inactivo">
                                            <CrudIcon :name="Number(row[column.index]) ? 'check' : 'xmark'" />
                                        </span>
                                    </template>
                                    <img v-else-if="column.type === 'image' && cellUrl(column, row[column.index])"
                                        :src="cellUrl(column, row[column.index])" :width="column.filewidth" :alt="column.label">
                                    <a v-else-if="['file', 'securefile', 'url'].includes(column.type) && cellUrl(column, row[column.index])"
                                        :href="cellUrl(column, row[column.index])" :target="column.target" rel="noopener">
                                        <template v-if="column.type === 'url'">{{ row[column.index] }}</template>
                                        <template v-else><CrudIcon name="cloud-arrow-down" /><span class="visually-hidden">{{ labels.descargar }}</span></template>
                                    </a>
                                    <template v-else>{{ cellText(column, row[column.index]) }}</template>
                                </td>
                                <td v-if="hasActions" class="text-end">
                                    <div class="d-inline-flex align-items-center gap-1">
                                        <a v-for="(action, index) in schema.extraButtons" :key="index"
                                            class="btn btn-sm" :class="action.class === 'default' ? 'btn-light' : action.class"
                                            :href="customUrl(action, row.DT_RowId)" :target="action.target || null" rel="noopener"
                                            :aria-label="action.title" :title="action.title"
                                            @click="action.confirm && confirmAction($event, action.confirmmessage)">
                                            <i :class="action.icon" aria-hidden="true"></i>
                                        </a>
                                        <a v-if="schema.editUrl && row.DT_RowOptions?.update !== false" class="btn btn-sm btn-light" :href="rowUrl(schema.editUrl, row.DT_RowId)"
                                            :aria-label="row.DT_RowOptions?.view ? labels.ver : labels.editar" :title="row.DT_RowOptions?.view ? labels.ver : labels.editar"><CrudIcon :name="row.DT_RowOptions?.view ? 'magnifying-glass' : 'pencil'" /></a>
                                        <form v-if="schema.deleteUrl && row.DT_RowOptions?.destroy !== false" :action="rowUrl(schema.deleteUrl, row.DT_RowId)"
                                            method="POST" class="d-inline-flex m-0" @submit="confirmAction($event, labels.seguro)">
                                            <input type="hidden" name="_token" :value="csrfToken">
                                            <input type="hidden" name="_method" value="DELETE">
                                            <button type="submit" class="btn btn-sm btn-light text-danger"
                                                :aria-label="labels.eliminar" :title="labels.eliminar"><CrudIcon name="trash" /></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="!failed && (!loading || filtered > 0)"
                    class="d-flex flex-column flex-sm-row flex-wrap align-items-center justify-content-between gap-2 border-top mt-3 pt-3">
                    <div class="small text-muted" role="status">{{ loading ? labels.sProcessing : info }}</div>
                    <nav v-if="pageCount > 1" :aria-label="labels.paginacion">
                        <ul class="pagination pagination-sm flex-wrap justify-content-center mb-0">
                            <li v-for="action in paginationActions.filter(action => action.before)" :key="action.icon" class="page-item">
                                <button type="button" class="page-link btn-sm" :title="action.label" :aria-label="action.label"
                                    :disabled="action.disabled" @click="goTo(action.page)"><CrudIcon :name="action.icon" /></button>
                            </li>
                            <li v-for="number in pageButtons" :key="number" class="page-item" :class="{ active: number === page }">
                                <button v-if="typeof number === 'number'" type="button" class="page-link btn-sm"
                                    :aria-label="labels.pagina.replace(':number', number)" :aria-current="number === page ? 'page' : null"
                                    @click="number !== page && goTo(number)">{{ number }}</button>
                                <span v-else class="page-link" aria-hidden="true">…</span>
                            </li>
                            <li v-for="action in paginationActions.filter(action => !action.before)" :key="action.icon" class="page-item">
                                <button type="button" class="page-link btn-sm" :title="action.label" :aria-label="action.label"
                                    :disabled="action.disabled" @click="goTo(action.page)"><CrudIcon :name="action.icon" /></button>
                            </li>
                        </ul>
                    </nav>
                </div>
            </template>
        </div>
    </div>
</template>

<style scoped>
.crud-filters {
    max-width: min(100%, 30rem);
}

.crud-filters-open {
    width: 30rem;
}
</style>
