<template>
  <div class="max-w-3xl mx-auto p-4 md:p-6">
    <div class="mb-6">
      <router-link to="/parametres" class="text-sm text-primary hover:underline mb-2 inline-block">
        ← Retour aux paramètres
      </router-link>
      <h1 class="text-2xl font-bold text-gray-800">Prix de vente</h1>
      <p class="text-sm text-gray-500 mt-1">
        Pourcentage ajouté au prix d'achat pour calculer automatiquement les prix de vente dans /stocks.
      </p>
    </div>

    <div v-if="loading" class="text-center py-12 text-gray-500">
      <i class="fas fa-spinner fa-spin mr-2"></i> Chargement...
    </div>

    <form v-else @submit.prevent="save" class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-4">
      <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Prix de vente interne (%)</label>
          <input v-model.number="form.marge_interne" type="number" min="0" step="0.01" required
            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-primary focus:border-transparent" />
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Prix de vente externe (%)</label>
          <input v-model.number="form.marge_externe" type="number" min="0" step="0.01" required
            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-primary focus:border-transparent" />
        </div>
      </div>

      <div class="p-3 bg-blue-50 rounded-lg border border-blue-200 text-sm text-blue-900">
        Exemple pour un prix d'achat de {{ format(exemple) }} Ar :
        interne <strong>{{ format(applyMargin(exemple, form.marge_interne)) }} Ar</strong>,
        externe <strong>{{ format(applyMargin(exemple, form.marge_externe)) }} Ar</strong>.
      </div>

      <div class="flex gap-3 pt-4 border-t border-gray-100">
        <button type="submit" :disabled="saving"
          class="px-5 py-2 bg-primary text-white rounded-lg hover:bg-blue-600 disabled:opacity-50">
          <i v-if="saving" class="fas fa-spinner fa-spin mr-2"></i>
          {{ saving ? 'Enregistrement...' : 'Enregistrer' }}
        </button>
        <router-link to="/parametres"
          class="px-5 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50">
          Annuler
        </router-link>
      </div>
    </form>
  </div>
</template>

<script>
import { onMounted, reactive, ref } from "vue";
import { toast } from "vue-sonner";
import { applyMargin, defaultStockPricing, getStockPricing, saveStockPricing } from "../services/stockPricing.js";

export default {
  name: "StockPricingSettings",
  setup() {
    const loading = ref(true);
    const saving = ref(false);
    const exemple = 10000;
    const form = reactive({ ...defaultStockPricing });

    const format = (n) => (n === "" ? "-" : Number(n).toLocaleString("fr-FR"));

    const load = async () => {
      loading.value = true;
      try {
        const response = await getStockPricing();
        if (response.data?.status && response.data?.data) {
          Object.assign(form, response.data.data);
        }
      } catch (error) {
        console.error(error);
        toast.error("Impossible de charger les pourcentages de prix.");
      } finally {
        loading.value = false;
      }
    };

    const save = async () => {
      saving.value = true;
      try {
        const response = await saveStockPricing({ ...form });
        if (response.data?.status) {
          toast.success(response.data.message || "Pourcentages enregistrés.");
          if (response.data.data) Object.assign(form, response.data.data);
        } else {
          toast.error(response.data?.message || "Erreur lors de l'enregistrement.");
        }
      } catch (error) {
        toast.error(error.response?.data?.message || "Erreur lors de l'enregistrement.");
      } finally {
        saving.value = false;
      }
    };

    onMounted(load);

    return { loading, saving, form, save, exemple, format, applyMargin };
  },
};
</script>
