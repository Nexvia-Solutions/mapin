const express = require("express");

const admin = express();
admin.get("/ping", ping);

function ping(req, res) {
  res.send("pong");
}

module.exports = admin;
