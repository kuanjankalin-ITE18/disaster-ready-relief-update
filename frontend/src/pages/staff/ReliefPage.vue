<script setup>
// Staff: Relief distribution (RELIEF_ITEMS and RELIEF_DISTRIBUTIONS tables)
// Connected to the Laravel API:
//   GET   /relief-items              stock of each item
//   POST  /relief-items              add a new item with the quantity received
//   PATCH /relief-items/{id}/stock   add received goods to an item's stock
//   GET  /relief-distributions    latest 100 releases
//   POST /relief-distributions    record a release (the API also reduces the stock)
//   GET  /households              list for the "Household" dropdown
import { computed, onMounted, reactive, ref } from "vue";
import api from "../../api";
import { showToast } from "../../composables/toast.js";
import { formatDateTime, formatNumber } from "../../utils/format.js";
import { mapDistribution, mapHousehold } from "../../utils/mappers.js";
import { focusFirstError } from "../../utils/validation.js";

const items = ref([]);
const distributions = ref([]);
const households = ref([]);
const loading = ref(true);
const loadError = ref("");
const today = new Date().toLocaleDateString("en-CA", { timeZone: "Asia/Manila" });
const coverageForm = reactive({ from: today, to: today });
const coverageRange = ref({ ...coverageForm });
const coverageError = ref("");
const coverageReport = ref({ release_count: 0, puroks: [], items: [] });
const releaseCounts = computed(() => new Map(coverageReport.value.puroks.map(
  ({ purok, release_count }) => [purok, release_count],
)));
const coverageStatus = ref("loading");
const puroks = Array.from({ length: 23 }, (_, index) => index + 1);

const datedStock = computed(() => items.value.flatMap((item) =>
  (item.stock_batches ?? []).map((batch) => ({ ...batch, name: item.name, unit: item.unit }))
).sort((first, second) => first.expires_on.localeCompare(second.expires_on)));

function availableStock(item) {
  const expired = (item.stock_batches ?? [])
    .filter((batch) => batch.expires_on < today)
    .reduce((total, batch) => total + batch.quantity_remaining, 0);
  return item.quantity_in_stock - expired;
}

let coverageRequest = 0;
async function loadCoverage() {
  const request = ++coverageRequest;
  coverageStatus.value = "loading";
  try {
    const { data } = await api.get("/relief-coverage", { params: { ...coverageRange.value, summary: 1 } });
    if (request !== coverageRequest) return;
    coverageReport.value = data;
    coverageStatus.value = "ready";
  } catch {
    if (request === coverageRequest) coverageStatus.value = "error";
  }
}

function applyCoverageRange() {
  coverageError.value = "";
  if (!coverageForm.from || !coverageForm.to || coverageForm.from > coverageForm.to) {
    coverageError.value = "Enter both dates. The end date must be on or after the start date.";
    return;
  }
  coverageRange.value = { ...coverageForm };
  loadCoverage();
}

function printCoverage() {
  window.print();
}

function downloadCoverage() {
  const { from, to } = coverageRange.value;
  const rows = [
    ["From", "To", "Purok", "Relief status", "Release records", "Item", "Quantity released", "Unit"],
    [from, to, "All puroks", "", coverageReport.value.release_count, "", "", ""],
    ...puroks.map((purok) => [from, to, purok, coverageLabel(purok), releaseCounts.value.get(purok) ?? 0, "", "", ""]),
    ...coverageReport.value.items.map((item) => [from, to, "All puroks", "", "", item.name, item.quantity, item.unit]),
  ];
  const csv = new Blob(["\uFEFF", rows.map((row) => row.map(csvCell).join(",")).join("\r\n") + "\r\n"], {
    type: "text/csv;charset=utf-8",
  });
  const url = URL.createObjectURL(csv);
  const link = document.createElement("a");
  link.href = url;
  link.download = `purok-coverage-${from}-to-${to}.csv`;
  link.click();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function csvCell(value) {
  const text = String(value);
  const safeText = /^[=+\-@\t\r\n]/.test(text) ? "'" + text : text;
  return '"' + safeText.replaceAll('"', '""') + '"';
}

function coverageLabel(purok) {
  const count = releaseCounts.value.get(purok) ?? 0;
  return count === 0 ? "No release recorded" : "Released";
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
// itemId is an item's id, or "new" for an item that is not in the list yet
const savingStock = ref(false);
const stockForm = reactive({ itemId: "", name: "", unit: "", quantity: "", expiresOn: "" });

onMounted(async () => {
  loadCoverage();
  try {
    const [itemList, distributionList, householdList] = await Promise.all([
      api.get("/relief-items"),
      api.get("/relief-distributions"),
      api.get("/households"),
    ]);
    items.value = itemList.data;
    distributions.value = distributionList.data.map(mapDistribution);
    households.value = householdList.data.map(mapHousehold);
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
    distributions.value.unshift(mapDistribution(data)); // newest first

    // the API reduced the stock, so show the new number on this page too
    const item = items.value.find((entry) => entry.id === data.relief_item_id);
    if (item) Object.assign(item, data.relief_item);
    loadCoverage();

    form.householdId = "";
    form.itemId = "";
    form.quantity = "";
    openForm.value = "";
    showToast("Distribution recorded.");
  } catch (e) {
    const apiErrors = e.response?.data?.errors;
    if (apiErrors?.household_id) errors["relief-household"] = apiErrors.household_id[0];
    else if (apiErrors?.relief_item_id) errors["relief-item"] = apiErrors.relief_item_id[0];
    else if (apiErrors?.quantity) errors["relief-quantity"] = apiErrors.quantity[0]; // e.g. not enough stock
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
  errors["stock-expiry"] = stockForm.expiresOn && stockForm.expiresOn < today
    ? "Enter today or a later date." : "";

  if (focusFirstError(errors, ["stock-item", "stock-name", "stock-unit", "stock-quantity", "stock-expiry"])) return;

  savingStock.value = true;
  try {
    const quantity = Number(stockForm.quantity);
    const batch = { quantity, expires_on: stockForm.expiresOn || null };
    if (isNew) {
      const { data } = await api.post("/relief-items", {
        name: stockForm.name.trim(),
        unit: stockForm.unit.trim(),
        ...batch,
      });
      items.value.push(data);
      items.value.sort((a, b) => a.name.localeCompare(b.name)); // same order as the API
      showToast(`${data.name} added.`);
    } else {
      const { data } = await api.patch(`/relief-items/${stockForm.itemId}/stock`, batch);
      const item = items.value.find((entry) => entry.id === data.id);
      if (item) Object.assign(item, data);
      showToast(`${formatNumber(quantity)} ${data.unit} of ${data.name} added to the stock.`);
    }

    stockForm.itemId = "";
    stockForm.name = "";
    stockForm.unit = "";
    stockForm.quantity = "";
    stockForm.expiresOn = "";
    openForm.value = "";
  } catch (e) {
    const apiErrors = e.response?.data?.errors;
    if (apiErrors?.name) errors["stock-name"] = apiErrors.name[0]; // e.g. item already in the list
    else if (apiErrors?.unit) errors["stock-unit"] = apiErrors.unit[0];
    else if (apiErrors?.quantity) errors["stock-quantity"] = apiErrors.quantity[0];
    else if (apiErrors?.expires_on) errors["stock-expiry"] = apiErrors.expires_on[0];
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

          <div class="field">
            <label for="stock-expiry">Expiry date (if applicable)</label>
            <input
              id="stock-expiry" v-model="stockForm.expiresOn" type="date" :min="today"
              aria-describedby="stock-expiry-error"
              :aria-invalid="errors['stock-expiry'] ? 'true' : null" @input="clearError('stock-expiry')"
            >
            <p v-if="errors['stock-expiry']" id="stock-expiry-error" class="field-error">{{ errors["stock-expiry"] }}</p>
          </div>

          <button type="submit" class="btn btn-primary" :disabled="savingStock">Save stock</button>
        </form>
      </section>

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
                  {{ item.name }} ({{ formatNumber(availableStock(item)) }} {{ item.unit }} available)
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

          <p class="list-meta">Stock with the earliest expiry is used first. Expired stock is excluded.</p>
          <button type="submit" class="btn btn-primary" :disabled="saving">Record distribution</button>
        </form>
      </section>

      <div class="grid grid-4">
        <div v-for="item in items" :key="item.id" class="card stat">
          <p class="stat-value">{{ formatNumber(availableStock(item)) }}</p>
          <p class="stat-label">{{ item.name }}</p>
          <p class="stat-note">Available ({{ item.unit }})</p>
        </div>
      </div>
      <p v-if="items.length === 0" class="list-meta">No relief items yet. Use “Add stock” to add one.</p>

      <section v-if="datedStock.length" class="card section-gap">
        <div class="card-head">
          <h2>Stock expiry</h2>
          <p>Earliest expiry first</p>
        </div>
        <div class="table-wrap">
          <table class="table">
            <thead>
              <tr><th>Item</th><th>Batch remaining</th><th>Expiry date</th><th>Status</th></tr>
            </thead>
            <tbody>
              <tr v-for="batch in datedStock" :key="batch.id">
                <td>{{ batch.name }}</td>
                <td>{{ formatNumber(batch.quantity_remaining) }} {{ batch.unit }}</td>
                <td>{{ batch.expires_on }}</td>
                <td>{{ batch.expires_on < today ? "Expired" : batch.expires_on === today ? "Expires today" : "Available" }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="card section-gap">
        <div class="card-head">
          <h2>Purok coverage map</h2>
          <p v-if="coverageStatus === 'ready'">{{ releaseCounts.size }} of {{ puroks.length }} puroks reached</p>
        </div>
        <form class="coverage-tools" novalidate @submit.prevent="applyCoverageRange">
          <div class="field">
            <label for="coverage-from">From</label>
            <input id="coverage-from" v-model="coverageForm.from" type="date">
          </div>
          <div class="field">
            <label for="coverage-to">To</label>
            <input id="coverage-to" v-model="coverageForm.to" type="date" :min="coverageForm.from">
          </div>
          <button type="submit" class="btn btn-primary">Show report</button>
          <button type="button" class="btn btn-outline" :disabled="coverageStatus !== 'ready'" @click="printCoverage">
            Print
          </button>
          <button type="button" class="btn btn-outline" :disabled="coverageStatus !== 'ready'" @click="downloadCoverage">
            Download CSV
          </button>
        </form>
        <p v-if="coverageError" class="field-error" role="alert">{{ coverageError }}</p>
        <template v-if="coverageStatus === 'ready'">
          <p class="list-meta">
            {{ coverageRange.from }} to {{ coverageRange.to }} · Green means at least one household received relief.
            Red means no release was recorded.
          </p>
          <h3>Total released</h3>
          <p>{{ formatNumber(coverageReport.release_count) }} release records</p>
          <ul v-if="coverageReport.items.length" class="release-totals">
            <li v-for="item in coverageReport.items" :key="item.id">
              {{ item.name }} <strong>{{ formatNumber(item.quantity) }} {{ item.unit }}</strong>
            </li>
          </ul>
          <ul class="purok-map" aria-label="Relief coverage by purok">
            <li v-for="purok in puroks" :key="purok">
              <span class="coverage-dot" :class="{ served: releaseCounts.has(purok) }" aria-hidden="true"></span>
              <strong>Purok {{ purok }}</strong>
              <span>{{ coverageLabel(purok) }} · {{ formatNumber(releaseCounts.get(purok) ?? 0) }}</span>
            </li>
          </ul>
        </template>
        <p v-else-if="coverageStatus === 'loading'" role="status">Loading purok coverage…</p>
        <template v-else-if="coverageStatus === 'error'">
          <p class="field-error" role="alert">Could not load purok coverage.</p>
          <button type="button" class="btn btn-outline" @click="loadCoverage">Retry</button>
        </template>
      </section>

      <Teleport v-if="coverageStatus === 'ready'" to="body">
        <section class="coverage-print-report">
          <h1>Disaster Ready — Purok Relief Coverage</h1>
          <p>Barangay Ampayon, Butuan City</p>
          <p>{{ coverageRange.from }} to {{ coverageRange.to }} · {{ releaseCounts.size }} of {{ puroks.length }} puroks reached</p>
          <p>Total release records <strong>{{ formatNumber(coverageReport.release_count) }}</strong></p>
          <ul v-if="coverageReport.items.length">
            <li v-for="item in coverageReport.items" :key="item.id">
              {{ item.name }} <strong>{{ formatNumber(item.quantity) }} {{ item.unit }}</strong>
            </li>
          </ul>
          <p>Released means at least one household received relief during the selected range.</p>
          <table>
            <thead><tr><th>Purok</th><th>Relief status</th><th>Release records</th></tr></thead>
            <tbody>
              <tr v-for="purok in puroks" :key="purok">
                <td>Purok {{ purok }}</td>
                <td>{{ coverageLabel(purok) }}</td>
                <td>{{ formatNumber(releaseCounts.get(purok) ?? 0) }}</td>
              </tr>
            </tbody>
          </table>
        </section>
      </Teleport>

      <section class="card section-gap">
        <div class="card-head">
          <h2>Recent distributions</h2>
          <p>{{ distributions.length }} records</p>
        </div>
        <div class="table-wrap">
          <table class="table">
            <thead>
              <tr>
                <th>Household</th>
                <th>Item</th>
                <th>Quantity</th>
                <th>Date</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="record in distributions" :key="record.id">
                <td>
                  <strong>{{ record.household?.head_name }}</strong>
                  <span class="cell-note">{{ record.purok ?? record.household?.purok }}</span>
                </td>
                <td>{{ record.item?.name }}</td>
                <td>{{ record.quantity }} {{ record.item?.unit }}</td>
                <td>{{ formatDateTime(record.distributed_at) }}</td>
              </tr>
              <tr v-if="distributions.length === 0">
                <td colspan="4" class="empty-cell">No distributions recorded yet.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>
  </div>
</template>

<style scoped>
.coverage-tools {
  display: flex;
  align-items: end;
  flex-wrap: wrap;
  gap: 0.65rem;
}

.coverage-tools .field {
  margin-bottom: 0;
}

.release-totals {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  padding: 0;
  margin: 0.5rem 0 1rem;
  list-style: none;
}

.release-totals li {
  padding: 0.4rem 0.65rem;
  background: #edf6f4;
  border-radius: 0.5rem;
}

.coverage-print-report {
  display: none;
}

@media print {
  :global(body:has(> .coverage-print-report) > :not(.coverage-print-report)) {
    display: none !important;
  }

  .coverage-print-report {
    display: block;
    color: black;
    background: white;
  }

  .coverage-print-report table {
    width: 100%;
    border-collapse: collapse;
  }

  .coverage-print-report th,
  .coverage-print-report td {
    padding: 0.2rem 0.5rem;
    border: 1px solid #666;
    text-align: left;
  }

  .coverage-print-report tr {
    break-inside: avoid;
  }
}

.purok-map {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(7.75rem, 1fr));
  gap: 0.5rem;
  margin: 0;
  padding: 0;
  list-style: none;
}

.purok-map li {
  display: grid;
  grid-template-columns: auto 1fr;
  align-items: center;
  gap: 0.15rem 0.45rem;
  padding: 0.6rem;
  border: 1px solid #d5e3e0;
  border-radius: 0.5rem;
}

.purok-map li span:last-child {
  grid-column: 2;
  font-size: 0.8rem;
}

.coverage-dot {
  width: 0.75rem;
  height: 0.75rem;
  border-radius: 50%;
  background: #b42318;
}

.coverage-dot.served {
  background: #137747;
}
</style>
