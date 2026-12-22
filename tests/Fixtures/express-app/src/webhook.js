const http = require("http");

function receive(req, res) {
  res.end();
}

http.createServer((req, res) => {
  if (req.method === "POST" && req.url === "/webhook") return receive(req, res);
  res.statusCode = 404;
  res.end();
}).listen(3001);

module.exports = { receive };
