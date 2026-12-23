function requireRight(right, options) {
  return (req, res, next) => next();
}

module.exports = { requireRight };
