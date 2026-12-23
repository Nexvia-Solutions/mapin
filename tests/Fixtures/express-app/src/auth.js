async function signIn(req, res) {
  res.json({ token: "t" });
}

function requireUser(req, res, next) {
  next();
}

module.exports = { signIn, requireUser };
