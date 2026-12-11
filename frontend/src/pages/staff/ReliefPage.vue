<script setup>
import { computed, onMounted, reactive, ref, watch } from "vue";
import api from "../../api";
import { showToast } from "../../composables/toast.js";
import { formatDateTime, formatNumber } from "../../utils/format.js";
import { mapDistribution, mapHousehold } from "../../utils/mappers.js";
import { focusFirstError } from "../../utils/validation.js";

const items = ref([]);
const distributions = ref([]);
const households = ref([]);
const loading = ref(true);
const loadingDistributions = ref(false);
const downloading = ref(false);
const loadError = ref("");

// Date search & sort state
const filterDate = ref("");
const sortOrder = ref("desc"); // "desc" = newest first, "asc" = oldest first

// Calendar state
const availableDates = ref([]); // e.g. ["2026-11-05", "2026-11-08"]
const showCalendar = ref(false);
const calendarMonth = ref(new Date());

const availableDateSet = computed(() => new Set(availableDates.value));

const calendarTitle = computed(() =>
  calendarMonth.value.toLocaleString("en-US", { month: "long", year: "numeric" })
);

const calendarDays = computed(() => {
  const year = calendarMonth.value.getFullYear();
  const month = calendarMonth.value.getMonth();
  const firstDayOfWeek = new Date(year, month, 1).getDay(); // 0 = Sun
  const daysInMonth = new Date(year, month + 1, 0).getDate();

  const cells = [];
  for (let i = 0; i < firstDayOfWeek; i++) {
    cells.push({ empty: true, key: `empty-${i}` });
  }
  for (let day = 1; day <= daysInMonth; day++) {
    const iso = `${year}-${String(month + 1).padStart(2, "0")}-${String(day).padStart(2, "0")}`;
    const hasData = availableDateSet.value.has(iso);
    cells.push({
      empty: false,
      key: iso,
      day,
      iso,
      hasData,
      selected: filterDate.value === iso,
    });
  }
  return cells;
});

function prevMonth() {
  const d = calendarMonth.value;
  calendarMonth.value = new Date(d.getFullYear(), d.getMonth() - 1, 1);
}

function nextMonth() {
  const d = calendarMonth.value;
  calendarMonth.value = new Date(d.getFullYear(), d.getMonth() + 1, 1);
}

function selectCalendarDate(cell) {
  if (!cell.hasData) return;
  filterDate.value = filterDate.value === cell.iso ? "" : cell.iso;
  showCalendar.value = false;
}

async function fetchAvailableDates() {
  try {
    const { data } = await api.get("/relief-distributions/dates");
    availableDates.value = data;
    if (data.length > 0 && !filterDate.value) {
      const [y, m] = data[data.length - 1].split("-").map(Number);
      calendarMonth.value = new Date(y, m - 1, 1);
    }
  } catch {
    // Keep empty if dates fail to load
  }
}

// which form is open: "" (none), "stock" or "distribution"
const openForm = ref("");

function toggleForm(name) {
  openForm.value = openForm.value === name ? "" : name;
}

// ----- New distribution form -----
const saving = ref(false);
const form = reactive({ householdId: "", itemId: "", quantity: "" });
const errors = reactive({});

// ----- Add stock form (goods received) -----
const savingStock = ref(false);
const stockForm = reactive({ itemId: "", name: "", unit: "", quantity: "" });

async function fetchDistributions() {
  loadingDistributions.value = true;
  try {
    const params = { sort: sortOrder.value };
    if (filterDate.value) params.date = filterDate.value;

    const { data } = await api.get("/relief-distributions", { params });
    distributions.value = data.map(mapDistribution);
  } catch {
    showToast("Could not filter distributions. Please try again.");
  } finally {
    loadingDistributions.value = false;
  }
}

watch([filterDate, sortOrder], () => {
  fetchDistributions();
});

function clearDateFilter() {
  filterDate.value = "";
}

function toggleDateSort() {
  sortOrder.value = sortOrder.value === "desc" ? "asc" : "desc";
}

async function downloadCsv() {
  downloading.value = true;
  try {
    const params = { sort: sortOrder.value };
    if (filterDate.value) params.date = filterDate.value;

    const response = await api.get("/relief-distributions/export", {
      params,
      responseType: "blob",
    });

    const url = window.URL.createObjectURL(new Blob([response.data], { type: "text/csv" }));
    const link = document.createElement("a");
    link.href = url;
    const suffix = filterDate.value || new Date().toISOString().slice(0, 10);
    link.setAttribute("download", `relief-distributions-${suffix}.csv`);
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.URL.revokeObjectURL(url);
  } catch {
    showToast("Could not download the file. Please try again.");
  } finally {
    downloading.value = false;
  }
}

onMounted(async () => {
  try {
    const [itemList, distributionList, householdList] = await Promise.all([
      api.get("/relief-items"),
      api.get("/relief-distributions", { params: { sort: sortOrder.value } }),
      api.get("/households"),
    ]);
    items.value = itemList.data;
    distributions.value = distributionList.data.map(mapDistribution);
    households.value = householdList.data.map(mapHousehold);
    await fetchAvailableDates();
  } catch (e) {
    loadError.value = "Could not load the relief records. Please try again.";
  } finally {
    loading.value = false;
  }
});

function clearError(fieldId) {
  errors[fieldId] = "";
}

async function recordDistribution() {
  errors["relief-household"] = form.householdId === "" ? "Choose the household." : "";
  errors["relief-item"] = form.itemId === "" ? "Choose the relief item." : "";
  errors["relief-quantity"] = Number(form.quantity) >= 1 ? "" : "Enter a quantity of 1 or more.";

  if (focusFirstError(errors, ["relief-household", "relief-item", "relief-quantity"])) return;

  saving.value = true;
  try {
    const { data } = await api.post("/relief-distributions", {
      household_id: form.householdId,
      relief_item_id: form.itemId,
      quantity: Number(form.quantity),
    });

    const item = items.value.find((entry) => entry.id === data.relief_item_id);
    if (item) item.quantity_in_stock = data.relief_item.quantity_in_stock;

    form.householdId = "";
    form.itemId = "";
    form.quantity = "";
    openForm.value = "";
    showToast("Distribution recorded.");

    // Refresh list & calendar dates so active filter & green dates stay accurate
    await fetchDistributions();
    await fetchAvailableDates();
  } catch (e) {
    const apiErrors = e.response?.data?.errors;
    if (apiErrors?.household_id) errors["relief-household"] = apiErrors.household_id[0];
    else if (apiErrors?.relief_item_id) errors["relief-item"] = apiErrors.relief_item_id[0];
    else if (apiErrors?.quantity) errors["relief-quantity"] = apiErrors.quantity[0];
    else showToast("The distribution was NOT saved. Please try again.");
  } finally {
    saving.value = false;
  }
}

async function addStock() {
  const isNew = stockForm.itemId === "new";
  errors["stock-item"] = stockForm.itemId === "" ? "Choose the relief item." : "";
  errors["stock-name"] = isNew && stockForm.name.trim() === "" ? "Enter the name of the item." : "";
  errors["stock-unit"] = isNew && stockForm.unit.trim() === "" ? "Enter the unit, for example kg or packs." : "";
  errors["stock-quantity"] = Number.isInteger(Number(stockForm.quantity)) && Number(stockForm.quantity) >= 1
    ? "" : "Enter a quantity of 1 or more.";

  if (focusFirstError(errors, ["stock-item", "stock-name", "stock-unit", "stock-quantity"])) return;

  savingStock.value = true;
  try {
    const quantity = Number(stockForm.quantity);
    if (isNew) {
      const { data } = await api.post("/relief-items", {
        name: stockForm.name.trim(),
        unit: stockForm.unit.trim(),
        quantity,
      });
      items.value.push(data);
      items.value.sort((a, b) => a.name.localeCompare(b.name));
      showToast(`${data.name} added.`);
    } else {
      const { data } = await api.patch(`/relief-items/${stockForm.itemId}/stock`, { quantity });
      const item = items.value.find((entry) => entry.id === data.id);
      if (item) item.quantity_in_stock = data.quantity_in_stock;
      showToast(`${formatNumber(quantity)} ${data.unit} of ${data.name} added to the stock.`);
    }

    stockForm.itemId = "";
    stockForm.name = "";
    stockForm.unit = "";
    stockForm.quantity = "";
    openForm.value = "";
  } catch (e) {
    const apiErrors = e.response?.data?.errors;
    if (apiErrors?.name) errors["stock-name"] = apiErrors.name[0];
    else if (apiErrors?.unit) errors["stock-unit"] = apiErrors.unit[0];
    else if (apiErrors?.quantity) errors["stock-quantity"] = apiErrors.quantity[0];
    else showToast("The stock was NOT saved. Please try again.");
  } finally {
    savingStock.value = false;
  }
}
</script>

<template>
  <div class="page">
    <div class="page-head">
      <div>
        <h2 class="page-subtitle">Relief stock and releases to households.</h2>
      </div>
      <div class="button-row no-margin">
        <button
          type="button" class="btn btn-outline" :aria-expanded="openForm === 'stock'"
          :disabled="loading || loadError !== ''" @click="toggleForm('stock')"
        >
          {{ openForm === "stock" ? "Close" : "Add stock" }}
        </button>
        <button
          type="button" class="btn btn-primary" :aria-expanded="openForm === 'distribution'"
          :disabled="loading || loadError !== ''" @click="toggleForm('distribution')"
        >
          {{ openForm === "distribution" ? "Close" : "New distribution" }}
        </button>
      </div>
    </div>

    <p v-if="loading" role="status">Loading relief records…</p>
    <p v-else-if="loadError" class="field-error" role="alert">{{ loadError }}</p>

    <template v-else>
      <!-- Add stock form -->
      <section v-if="openForm === 'stock'" class="card section-gap-bottom">
        <div class="card-head">
          <h2>Add stock</h2>
          <p>Relief goods received by the barangay.</p>
        </div>

        <form novalidate @submit.prevent="addStock">
          <div class="field">
            <label for="stock-item">Relief item</label>
            <select
              id="stock-item" v-model="stockForm.itemId" aria-describedby="stock-item-error"
              :aria-invalid="errors['stock-item'] ? 'true' : null" @change="clearError('stock-item')"
            >
              <option value="">Choose an item</option>
              <option v-for="item in items" :key="item.id" :value="item.id">
                {{ item.name }} ({{ formatNumber(item.quantity_in_stock) }} {{ item.unit }} in stock)
              </option>
              <option value="new">New item (not in the list)</option>
            </select>
            <p v-if="errors['stock-item']" id="stock-item-error" class="field-error">{{ errors["stock-item"] }}</p>
          </div>

          <div v-if="stockForm.itemId === 'new'" class="filters">
            <div class="field">
              <label for="stock-name">Name of the item</label>
              <input
                id="stock-name" v-model="stockForm.name" type="text" maxlength="100" placeholder="For example: Rice"
                aria-describedby="stock-name-error"
                :aria-invalid="errors['stock-name'] ? 'true' : null" @input="clearError('stock-name')"
              >
              <p v-if="errors['stock-name']" id="stock-name-error" class="field-error">{{ errors["stock-name"] }}</p>
            </div>
            <div class="field">
              <label for="stock-unit">Unit</label>
              <input
                id="stock-unit" v-model="stockForm.unit" type="text" maxlength="30" placeholder="For example: kg, packs, pieces"
                aria-describedby="stock-unit-error"
                :aria-invalid="errors['stock-unit'] ? 'true' : null" @input="clearError('stock-unit')"
              >
              <p v-if="errors['stock-unit']" id="stock-unit-error" class="field-error">{{ errors["stock-unit"] }}</p>
            </div>
          </div>

          <div class="field">
            <label for="stock-quantity">Quantity received</label>
            <input
              id="stock-quantity" v-model="stockForm.quantity" type="number" min="1" inputmode="numeric"
              aria-describedby="stock-quantity-error"
              :aria-invalid="errors['stock-quantity'] ? 'true' : null" @input="clearError('stock-quantity')"
            >
            <p v-if="errors['stock-quantity']" id="stock-quantity-error" class="field-error">{{ errors["stock-quantity"] }}</p>
          </div>

          <button type="submit" class="btn btn-primary" :disabled="savingStock">Save stock</button>
        </form>
      </section>

      <!-- New distribution form -->
      <section v-if="openForm === 'distribution'" class="card section-gap-bottom">
        <div class="card-head">
          <h2>New distribution</h2>
        </div>

        <form novalidate @submit.prevent="recordDistribution">
          <div class="field">
            <label for="relief-household">Household</label>
            <select
              id="relief-household" v-model="form.householdId" aria-describedby="relief-household-error"
              :aria-invalid="errors['relief-household'] ? 'true' : null" @change="clearError('relief-household')"
            >
              <option value="">Choose a household</option>
              <option v-for="household in households" :key="household.id" :value="household.id">
                {{ household.head_name }} ({{ household.purok }})
              </option>
            </select>
            <p v-if="errors['relief-household']" id="relief-household-error" class="field-error">{{ errors["relief-household"] }}</p>
          </div>

          <div class="filters">
            <div class="field">
              <label for="relief-item">Relief item</label>
              <select
                id="relief-item" v-model="form.itemId" aria-describedby="relief-item-error"
                :aria-invalid="errors['relief-item'] ? 'true' : null" @change="clearError('relief-item')"
              >
                <option value="">Choose an item</option>
                <option v-for="item in items" :key="item.id" :value="item.id">
                  {{ item.name }} ({{ formatNumber(item.quantity_in_stock) }} {{ item.unit }} in stock)
                </option>
              </select>
              <p v-if="errors['relief-item']" id="relief-item-error" class="field-error">{{ errors["relief-item"] }}</p>
            </div>
            <div class="field">
              <label for="relief-quantity">Quantity</label>
              <input
                id="relief-quantity" v-model="form.quantity" type="number" min="1" inputmode="numeric"
                aria-describedby="relief-quantity-error"
                :aria-invalid="errors['relief-quantity'] ? 'true' : null" @input="clearError('relief-quantity')"
              >
              <p v-if="errors['relief-quantity']" id="relief-quantity-error" class="field-error">{{ errors["relief-quantity"] }}</p>
            </div>
          </div>

          <button type="submit" class="btn btn-primary" :disabled="saving">Record distribution</button>
        </form>
      </section>

      <!-- Stock cards -->
      <div class="grid grid-4">
        <div v-for="item in items" :key="item.id" class="card stat">
          <p class="stat-value">{{ formatNumber(item.quantity_in_stock) }}</p>
          <p class="stat-label">{{ item.name }}</p>
          <p class="stat-note">In stock ({{ item.unit }})</p>
        </div>
      </div>
      <p v-if="items.length === 0" class="list-meta">No relief items yet. Use “Add stock” to add one.</p>

      <!-- Distributions table with Calendar Date Search, Sort, and Download -->
      <section class="card section-gap">
        <div class="card-head">
          <div>
            <h2>Recent distributions</h2>
            <p>{{ distributions.length }} {{ distributions.length === 1 ? "record" : "records" }}</p>
          </div>
          <button
            type="button"
            class="btn btn-outline"
            :disabled="downloading || distributions.length === 0"
            @click="downloadCsv"
          >
            {{ downloading ? "Downloading…" : "Download CSV" }}
          </button>
        </div>

        <div class="filters section-gap-bottom">
          <div class="field calendar-wrapper">
            <label>Search by date</label>
            <div class="button-row no-margin">
              <button
                type="button"
                class="btn btn-outline"
                @click="showCalendar = !showCalendar"
              >
                {{ filterDate || "Choose a date" }}
              </button>
              <button
                v-if="filterDate"
                type="button"
                class="btn btn-outline"
                @click="clearDateFilter"
              >
                Clear
              </button>
            </div>

            <div v-if="showCalendar" class="date-popover card">
              <div class="date-popover-head">
                <button type="button" class="btn btn-outline btn-sm" @click="prevMonth">‹</button>
                <strong>{{ calendarTitle }}</strong>
                <button type="button" class="btn btn-outline btn-sm" @click="nextMonth">›</button>
              </div>

              <div class="date-grid">
                <span v-for="d in ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa']" :key="d" class="date-weekday">
                  {{ d }}
                </span>

                <template v-for="cell in calendarDays" :key="cell.key">
                  <span v-if="cell.empty"></span>
                  <button
                    v-else
                    type="button"
                    class="date-cell"
                    :class="{
                      'date-available': cell.hasData,
                      'date-unavailable': !cell.hasData,
                      'date-selected': cell.selected,
                    }"
                    :disabled="!cell.hasData"
                    @click="selectCalendarDate(cell)"
                  >
                    {{ cell.day }}
                  </button>
                </template>
              </div>

              <div class="date-legend">
                <span><i class="dot dot-green"></i> Has records</span>
                <span><i class="dot dot-grey"></i> None</span>
              </div>
            </div>
          </div>

          <div class="field">
            <label for="distribution-date-sort">Sort by date</label>
            <select id="distribution-date-sort" v-model="sortOrder">
              <option value="desc">Newest first</option>
              <option value="asc">Oldest first</option>
            </select>
          </div>
        </div>

        <div class="table-wrap">
          <table class="table">
            <thead>
              <tr>
                <th>Household</th>
                <th>Item</th>
                <th>Quantity</th>
                <th>
                  <button
                    type="button"
                    class="btn btn-outline"
                    style="padding: 2px 8px; font-size: inherit;"
                    @click="toggleDateSort"
                  >
                    Date {{ sortOrder === "desc" ? "↓" : "↑" }}
                  </button>
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="loadingDistributions">
                <td colspan="4" class="empty-cell">Updating records…</td>
              </tr>
              <tr v-else v-for="record in distributions" :key="record.id">
                <td>
                  <strong>{{ record.household?.head_name }}</strong>
                  <span class="cell-note">{{ record.household?.purok }}</span>
                </td>
                <td>{{ record.item?.name }}</td>
                <td>{{ record.quantity }} {{ record.item?.unit }}</td>
                <td>{{ formatDateTime(record.distributed_at) }}</td>
              </tr>
              <tr v-if="!loadingDistributions && distributions.length === 0">
                <td colspan="4" class="empty-cell">
                  {{ filterDate ? "No distributions found on this date." : "No distributions recorded yet." }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>
  </div>
</template>

<style scoped>
.calendar-wrapper {
  position: relative;
}

.date-popover {
  position: absolute;
  top: 100%;
  left: 0;
  z-index: 20;
  width: 280px;
  margin-top: 6px;
  padding: 12px;
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.12);
}

.date-popover-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}

.btn-sm {
  padding: 2px 10px;
}

.date-grid {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  gap: 4px;
  text-align: center;
}

.date-weekday {
  font-size: 0.75rem;
  font-weight: 600;
  color: #6b7280;
  padding-bottom: 4px;
}

.date-cell {
  border: 1px solid transparent;
  border-radius: 6px;
  padding: 6px 0;
  font-size: 0.85rem;
  font-weight: 600;
}

.date-available {
  background-color: #dcfce7;
  color: #166534;
  border-color: #86efac;
  cursor: pointer;
}

.date-available:hover {
  background-color: #bbf7d0;
}

.date-selected {
  background-color: #16a34a !important;
  color: #ffffff !important;
  border-color: #15803d;
}

.date-unavailable {
  background-color: #f3f4f6;
  color: #9ca3af;
  cursor: not-allowed;
}

.date-legend {
  display: flex;
  gap: 14px;
  margin-top: 10px;
  padding-top: 8px;
  border-top: 1px solid #e5e7eb;
  font-size: 0.75rem;
  color: #4b5563;
}

.dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  margin-right: 4px;
}

.dot-green {
  background-color: #22c55e;
}

.dot-grey {
  background-color: #d1d5db;
}
</style>