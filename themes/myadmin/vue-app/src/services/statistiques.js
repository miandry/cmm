import axios from "axios";

const api = axios.create({
  baseURL: window.APP_DATA.baseUrl,
  headers: {
    Accept: "application/json",
    "Content-Type": "application/json",
  },
  withCredentials: true,
});

/**
 * type : "services" | "produits" | "frequentation"
 * params : { from: "YYYY-MM-DD", to: "YYYY-MM-DD" }
 */
export function getStatistiques(type, params = {}) {
  return api.get(`/api/clinic/statistiques/${type}`, { params });
}
