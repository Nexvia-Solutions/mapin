import express from "express";
import reports from "./reports.mjs";

const app = express();
app.use("/w", reports);
app.listen(3002);
