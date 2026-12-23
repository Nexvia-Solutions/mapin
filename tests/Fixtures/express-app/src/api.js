const express = require("express");
const { signIn, requireUser } = require("./auth");
const accounts = require("./accounts");
const { requireRight } = require("./rights");

const router = express.Router();
const wrap = (fn) => (req, res) => fn(req, res).catch(() => res.status(500).end());

// Before requireUser: anyone can sign in.
router.post("/session", wrap(signIn));
router.use(accounts.openRouter);

router.use(requireUser);
router.use(accounts.closedRouter);

const requireBoss = requireRight("manage_staff", { note: "only the boss" });

function listStaff() {
  return [];
}

async function updateStaff(req, res) {
  res.json({ id: req.params.id });
}

router.get("/staff", requireRight("view_staff"), wrap(async (req, res) => {
  res.json(listStaff());
}));

router.post("/staff/:id/promote", requireBoss, wrap(async (req, res) => {
  res.json({ promoted: req.params.id });
}));

router.patch(
  "/staff/:id",
  requireBoss,
  wrap(updateStaff),
);

router.route("/notes")
  .get(wrap(listNotes))
  .post(wrap(addNote));

async function listNotes(req, res) {
  res.json([]);
}

async function addNote(req, res) {
  res.status(201).end();
}

router.use("/reports", require("./reports"));

let dynamicPath = pickPath();
router.get(dynamicPath, wrap(listNotes));

function pickPath() {
  return "/later";
}

module.exports = router;
