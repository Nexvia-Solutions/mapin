import api from "./client";
import axios from "axios";

const NOTES_BASE = process.env.API_BASE ?? "/api";
const elsewhere = axios.create({ baseURL: window.location.origin });

export async function load(id, body) {
  await api.post("/session");
  await api.get("/staff");
  await api.patch(`/staff/${id}`, body);
  await api.get("https://elsewhere.test/staff");
  await fetch(`${NOTES_BASE}/notes`);
  await elsewhere.get("/health");
}
