<template>
  <main class="px-3 sm:px-6 py-4 sm:py-8 max-w-7xl mx-auto">
    <!-- En-tête -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4 sm:mb-6">
      <div>
        <h1 class="text-xl sm:text-2xl font-bold text-gray-900">{{ current.title }}</h1>
        <p class="text-sm sm:text-base text-gray-600">{{ current.subtitle }}</p>
      </div>
      <button @click="exportExcel" :disabled="loading || !rows.length"
        class="px-4 py-2 bg-white border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 flex items-center justify-center gap-2 text-sm disabled:opacity-50">
        <i class="fas fa-file-excel text-green-600"></i>
        Exporter Excel
      </button>
    </div>

    <!-- Onglets -->
    <div class="flex gap-1 border-b border-gray-200 mb-4 overflow-x-auto">
      <router-link v-for="tab in tabs" :key="tab.type" :to="tab.path"
        class="px-4 py-2 text-sm font-medium whitespace-nowrap border-b-2 -mb-px transition-colors"
        :class="tab.type === type ? 'border-primary text-primary' : 'border-transparent text-gray-500 hover:text-gray-700'">
        <i :class="tab.icon" class="mr-1"></i>
        {{ tab.label }}
      </router-link>
    </div>

    <!-- Période -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-3 sm:p-4 mb-4 flex flex-col lg:flex-row lg:items-end gap-3">
      <div class="flex flex-wrap gap-2">
        <button v-for="preset in presets" :key="preset.key" @click="applyPreset(preset.key)"
          class="px-3 py-1.5 rounded-full text-xs font-medium border transition-colors"
          :class="activePreset === preset.key ? 'bg-primary text-white border-primary' : 'bg-white text-gray-600 border-gray-200 hover:border-primary'">
          {{ preset.label }}
        </button>
      </div>
      <div class="flex flex-wrap items-end gap-2 lg:ml-auto">
        <label class="text-xs text-gray-500">
          Du
          <input type="date" v-model="from" :max="to" @change="onCustomDate"
            class="block mt-1 border border-gray-200 rounded-lg px-2 py-1.5 text-sm text-gray-800" />
        </label>
        <label class="text-xs text-gray-500">
          Au
          <input type="date" v-model="to" :min="from" @change="onCustomDate"
            class="block mt-1 border border-gray-200 rounded-lg px-2 py-1.5 text-sm text-gray-800" />
        </label>
      </div>
    </div>

    <div v-if="error" class="bg-red-50 text-red-700 border border-red-200 rounded-lg p-3 text-sm mb-4">
      {{ error }}
    </div>

    <!-- Indicateurs -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
      <div v-for="kpi in kpis" :key="kpi.label" class="bg-white rounded-xl border border-gray-100 shadow-sm p-4">
        <p class="text-xs text-gray-500">{{ kpi.label }}</p>
        <p class="font-bold text-gray-900 mt-1" :class="kpi.small ? 'text-sm sm:text-base leading-snug line-clamp-2' : 'text-lg sm:text-2xl'"
          :title="kpi.value">{{ loading ? '…' : kpi.value }}</p>
      </div>
    </div>

    <!-- Graphique -->
    <div class="bg-white p-4 rounded-xl border border-gray-100 shadow-sm mb-4">
      <h3 class="text-sm font-semibold text-gray-700 mb-3">{{ current.chartTitle }}</h3>
      <div class="h-72 relative">
        <Bar v-if="chartData.labels.length" :data="chartData" :options="chartOptions" />
        <div v-else class="flex items-center justify-center h-full text-gray-400 text-sm">
          {{ loading ? 'Chargement…' : 'Aucune donnée sur cette période.' }}
        </div>
      </div>
    </div>

    <!-- Tableau -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
      <div v-if="type !== 'frequentation'" class="p-3 border-b border-gray-100">
        <div class="relative max-w-sm">
          <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
          <input v-model="search" type="text" :placeholder="type === 'services' ? 'Rechercher un service…' : 'Rechercher un produit…'"
            class="w-full pl-8 pr-3 py-2 border border-gray-200 rounded-lg text-sm" />
        </div>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-gray-50 text-gray-600 text-xs uppercase">
            <tr>
              <th v-for="col in columns" :key="col.key" @click="sortBy(col.key)"
                class="px-4 py-3 font-semibold cursor-pointer select-none whitespace-nowrap"
                :class="col.numeric ? 'text-right' : 'text-left'">
                {{ col.label }}
                <i v-if="sortKey === col.key" class="fas text-[10px] ml-1"
                  :class="sortDir === 'asc' ? 'fa-arrow-up' : 'fa-arrow-down'"></i>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td :colspan="columns.length" class="px-4 py-8 text-center text-gray-400">Chargement…</td>
            </tr>
            <tr v-else-if="!displayedRows.length">
              <td :colspan="columns.length" class="px-4 py-8 text-center text-gray-400">Aucune donnée sur cette période.</td>
            </tr>
            <tr v-else v-for="(row, index) in displayedRows" :key="row.id || row.jour"
              class="border-t border-gray-100 hover:bg-gray-50">
              <td v-for="col in columns" :key="col.key" class="px-4 py-2.5 whitespace-nowrap"
                :class="col.numeric ? 'text-right tabular-nums' : 'text-left'">
                {{ col.format ? col.format(row[col.key], row, index) : row[col.key] }}
              </td>
            </tr>
          </tbody>
          <tfoot v-if="!loading && displayedRows.length" class="bg-gray-50 font-semibold border-t border-gray-200">
            <tr>
              <td v-for="col in columns" :key="col.key" class="px-4 py-3 whitespace-nowrap"
                :class="col.numeric ? 'text-right tabular-nums' : 'text-left'">
                {{ footer[col.key] ?? '' }}
              </td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
  </main>
</template>

<script>
import { ref, computed, watch } from "vue";
import { useRoute } from "vue-router";
import {
  Chart as ChartJS,
  Title,
  Tooltip,
  Legend,
  BarElement,
  CategoryScale,
  LinearScale,
} from "chart.js";
import { Bar } from "vue-chartjs";
import writeXlsxFile from "write-excel-file";
import { getStatistiques } from "../services/statistiques.js";

ChartJS.register(CategoryScale, LinearScale, BarElement, Title, Tooltip, Legend);

const pad = (n) => String(n).padStart(2, "0");
const toIso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const nf = new Intl.NumberFormat("fr-FR");
const ar = (v) => `${nf.format(Math.round(v || 0))} Ar`;
const num = (v) => nf.format(v || 0);
const frDate = (iso) => {
  const [y, m, d] = iso.split("-");
  return `${d}/${m}/${y}`;
};
const jours = ["dim.", "lun.", "mar.", "mer.", "jeu.", "ven.", "sam."];

const TABS = [
  { type: "services", label: "Services vendus", path: "/statistiques/services", icon: "fas fa-stethoscope" },
  { type: "produits", label: "Produits vendus", path: "/statistiques/produits", icon: "fas fa-pills" },
  { type: "frequentation", label: "Fréquentation", path: "/statistiques/frequentation", icon: "fas fa-users" },
];

const TEXTS = {
  services: {
    title: "Statistiques par service vendu",
    subtitle: "Nombre et montant des services vendus (ventes payées)",
    chartTitle: "Top 10 des services par montant",
  },
  produits: {
    title: "Statistiques par produit vendu",
    subtitle: "Quantités et montants des produits vendus (ventes payées)",
    chartTitle: "Top 10 des produits par montant",
  },
  frequentation: {
    title: "Nombre de fréquentation",
    subtitle: "Passages en file d'attente, ventes et clients par jour",
    chartTitle: "Fréquentation par jour",
  },
};

export default {
  name: "Statistiques",
  components: { Bar },
  props: {
    type: { type: String, default: "services" },
  },

  setup(props) {
    const route = useRoute();
    const loading = ref(false);
    const error = ref("");
    const rows = ref([]);
    const totaux = ref({});
    const search = ref("");
    const sortKey = ref("");
    const sortDir = ref("desc");
    const activePreset = ref("month");
    const from = ref("");
    const to = ref("");

    const presets = [
      { key: "today", label: "Aujourd'hui" },
      { key: "7d", label: "7 derniers jours" },
      { key: "month", label: "Ce mois" },
      { key: "lastmonth", label: "Mois dernier" },
      { key: "year", label: "Cette année" },
    ];

    const setPeriod = (key) => {
      const now = new Date();
      let start = new Date(now);
      let end = new Date(now);
      if (key === "7d") start.setDate(now.getDate() - 6);
      if (key === "month") start = new Date(now.getFullYear(), now.getMonth(), 1);
      if (key === "lastmonth") {
        start = new Date(now.getFullYear(), now.getMonth() - 1, 1);
        end = new Date(now.getFullYear(), now.getMonth(), 0);
      }
      if (key === "year") start = new Date(now.getFullYear(), 0, 1);
      from.value = toIso(start);
      to.value = toIso(end);
    };

    const current = computed(() => TEXTS[props.type] || TEXTS.services);

    const fetchData = async () => {
      if (!from.value || !to.value) return;
      loading.value = true;
      error.value = "";
      try {
        const { data } = await getStatistiques(props.type, { from: from.value, to: to.value });
        rows.value = data.rows || [];
        totaux.value = data.totaux || {};
      } catch (e) {
        rows.value = [];
        totaux.value = {};
        if (e.response?.status === 403) {
          error.value = "Vous n'avez pas accès aux statistiques.";
        } else if (e.response?.status !== 401) {
          error.value = "Impossible de charger les statistiques.";
        }
      } finally {
        loading.value = false;
      }
    };

    const applyPreset = (key) => {
      activePreset.value = key;
      setPeriod(key);
      fetchData();
    };

    const onCustomDate = () => {
      activePreset.value = "";
      fetchData();
    };

    const columns = computed(() => {
      if (props.type === "frequentation") {
        return [
          { key: "jour", label: "Jour", format: (v) => `${jours[new Date(v + "T00:00:00").getDay()]} ${frDate(v)}` },
          { key: "passages", label: "Passages (file d'attente)", numeric: true, format: num },
          { key: "ventes", label: "Ventes payées", numeric: true, format: num },
          { key: "clients", label: "Clients distincts", numeric: true, format: num },
        ];
      }
      const total = totaux.value.montant || 0;
      return [
        { key: "rang", label: "#", format: (v, r, i) => i + 1 },
        { key: "nom", label: props.type === "services" ? "Service" : "Produit" },
        { key: "quantite", label: "Quantité", numeric: true, format: num },
        { key: "commandes", label: "Ventes", numeric: true, format: num },
        { key: "montant", label: "Montant", numeric: true, format: ar },
        {
          key: "part",
          label: "Part",
          numeric: true,
          format: (v, r) => (total ? `${((r.montant / total) * 100).toFixed(1)} %` : "0 %"),
        },
      ];
    });

    const displayedRows = computed(() => {
      let list = rows.value;
      if (props.type !== "frequentation" && search.value.trim()) {
        const s = search.value.trim().toLowerCase();
        list = list.filter((r) => (r.nom || "").toLowerCase().includes(s));
      }
      if (sortKey.value && !["rang", "part"].includes(sortKey.value)) {
        const k = sortKey.value;
        const dir = sortDir.value === "asc" ? 1 : -1;
        list = [...list].sort((a, b) => {
          const x = a[k];
          const y = b[k];
          if (typeof x === "number" && typeof y === "number") return (x - y) * dir;
          return String(x).localeCompare(String(y), "fr") * dir;
        });
      }
      return list;
    });

    const sortBy = (key) => {
      if (key === "rang" || key === "part") key = "montant";
      if (sortKey.value === key) {
        sortDir.value = sortDir.value === "asc" ? "desc" : "asc";
      } else {
        sortKey.value = key;
        sortDir.value = key === "nom" || key === "jour" ? "asc" : "desc";
      }
    };

    const footer = computed(() => {
      const t = totaux.value;
      if (props.type === "frequentation") {
        return {
          jour: "Total",
          passages: num(t.passages),
          ventes: num(t.ventes),
          clients: `${num(t.clients)} sur la période`,
        };
      }
      return {
        nom: "Total",
        quantite: num(t.quantite),
        commandes: "",
        montant: ar(t.montant),
        part: "100 %",
      };
    });

    const kpis = computed(() => {
      const t = totaux.value;
      if (props.type === "frequentation") {
        const j = t.jours || 1;
        return [
          { label: "Passages en file d'attente", value: num(t.passages) },
          { label: "Moyenne par jour", value: num(Math.round(((t.passages || 0) / j) * 10) / 10) },
          { label: "Ventes payées", value: num(t.ventes) },
          { label: "Clients distincts", value: num(t.clients) },
        ];
      }
      const top = rows.value[0];
      return [
        { label: "Chiffre d'affaires", value: ar(t.montant) },
        { label: "Quantité vendue", value: num(t.quantite) },
        { label: props.type === "services" ? "Services différents" : "Produits différents", value: num(t.elements) },
        { label: "N° 1 des ventes", value: top ? top.nom : "–", small: true },
      ];
    });

    const chartData = computed(() => {
      if (props.type === "frequentation") {
        return {
          labels: rows.value.map((r) => frDate(r.jour).slice(0, 5)),
          datasets: [
            { label: "Passages", data: rows.value.map((r) => r.passages), backgroundColor: "#3b82f6", borderRadius: 4 },
            { label: "Clients distincts", data: rows.value.map((r) => r.clients), backgroundColor: "#10b981", borderRadius: 4 },
          ],
        };
      }
      const top = rows.value.slice(0, 10);
      return {
        labels: top.map((r) => (r.nom.length > 22 ? r.nom.slice(0, 21) + "…" : r.nom)),
        datasets: [
          { label: "Montant (Ar)", data: top.map((r) => r.montant), backgroundColor: "#3b82f6", borderRadius: 4 },
        ],
      };
    });

    const chartOptions = computed(() => ({
      responsive: true,
      maintainAspectRatio: false,
      indexAxis: props.type === "frequentation" ? "x" : "y",
      plugins: {
        legend: { display: props.type === "frequentation", position: "bottom" },
        tooltip: {
          callbacks: {
            label: (ctx) => {
              const v = props.type === "frequentation" ? ctx.parsed.y : ctx.parsed.x;
              return `${ctx.dataset.label} : ${props.type === "frequentation" ? num(v) : ar(v)}`;
            },
          },
        },
      },
      scales: {
        x: { grid: { display: props.type !== "frequentation" }, ticks: { font: { size: 11 } } },
        y: { grid: { display: props.type === "frequentation" }, ticks: { font: { size: 11 } } },
      },
    }));

    const exportExcel = async () => {
      const bold = (value, extra = {}) => ({ value, fontWeight: "bold", ...extra });
      const n = (value, extra = {}) => ({ value: Number(value) || 0, type: Number, format: "#,##0", ...extra });
      const t = (value, extra = {}) => ({ value: value == null ? "" : String(value), type: String, ...extra });
      const data = [];
      let widths = [];

      data.push([bold(current.value.title)]);
      data.push([t(`Période : du ${frDate(from.value)} au ${frDate(to.value)}`)]);
      data.push([]);

      if (props.type === "frequentation") {
        widths = [{ width: 18 }, { width: 26 }, { width: 16 }, { width: 18 }];
        data.push([bold("Jour"), bold("Passages (file d'attente)"), bold("Ventes payées"), bold("Clients distincts")]);
        displayedRows.value.forEach((r) => {
          data.push([
            { value: new Date(r.jour + "T00:00:00Z"), type: Date, format: "dd/mm/yyyy" },
            n(r.passages),
            n(r.ventes),
            n(r.clients),
          ]);
        });
        const tt = totaux.value;
        data.push([bold("Total"), n(tt.passages, { fontWeight: "bold" }), n(tt.ventes, { fontWeight: "bold" }), n(tt.clients, { fontWeight: "bold" })]);
      } else {
        const label = props.type === "services" ? "Service" : "Produit";
        const total = totaux.value.montant || 0;
        widths = [{ width: 6 }, { width: 40 }, { width: 12 }, { width: 10 }, { width: 16 }, { width: 10 }];
        data.push([bold("#"), bold(label), bold("Quantité"), bold("Ventes"), bold("Montant (Ar)"), bold("Part")]);
        displayedRows.value.forEach((r, i) => {
          data.push([
            n(i + 1),
            t(r.nom),
            n(r.quantite),
            n(r.commandes),
            n(r.montant),
            { value: total ? r.montant / total : 0, type: Number, format: "0.0%" },
          ]);
        });
        const tt = totaux.value;
        data.push([null, bold("Total"), n(tt.quantite, { fontWeight: "bold" }), null, n(tt.montant, { fontWeight: "bold" }), null]);
      }

      await writeXlsxFile(data, {
        columns: widths,
        sheet: "Statistiques",
        fileName: `statistiques-${props.type}-${from.value}_${to.value}.xlsx`,
      });
    };

    watch(
      () => props.type,
      () => {
        search.value = "";
        sortKey.value = "";
        rows.value = [];
        totaux.value = {};
        fetchData();
      },
    );

    setPeriod(activePreset.value);
    fetchData();

    return {
      tabs: TABS,
      presets,
      route,
      loading,
      error,
      rows,
      search,
      sortKey,
      sortDir,
      activePreset,
      from,
      to,
      current,
      columns,
      displayedRows,
      footer,
      kpis,
      chartData,
      chartOptions,
      applyPreset,
      onCustomDate,
      sortBy,
      exportExcel,
    };
  },
};
</script>
