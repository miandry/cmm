import axios from "axios";

const api = axios.create({
  baseURL: window.APP_DATA.baseUrl,
  headers: {
    Accept: "application/json",
    "Content-Type": "application/json",
  },
  withCredentials: true,
});

export const defaultStockPricing = {
  marge_interne: 50,
  marge_externe: 35,
};

export function getStockPricing() {
  return api.get("/api/clinic/stock-pricing");
}

export function saveStockPricing(data) {
  return api.post("/api/clinic/stock-pricing", data);
}

// Prix de vente = prix d'achat + pourcentage du prix d'achat, arrondi à l'ariary.
export function applyMargin(prixAchat, pourcentage) {
  const achat = Number(prixAchat);
  const marge = Number(pourcentage);
  if (!achat || achat <= 0 || Number.isNaN(marge)) return "";
  return Math.round(achat * (1 + marge / 100));
}
