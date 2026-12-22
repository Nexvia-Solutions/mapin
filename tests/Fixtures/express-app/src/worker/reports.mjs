import { Router } from "express";

const router = Router();
router.get("/daily", daily);

export function daily(req, res) {
  res.json([]);
}

export default router;
