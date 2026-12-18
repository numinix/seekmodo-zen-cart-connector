// Regression test for admin chat-console markdown XSS. Run with:
//   node tests/test_chat_console_markdown.js
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.join(__dirname, '..');
const versions = fs.readdirSync(path.join(root, 'zc_plugins', 'SeekmodoAiChatbot'))
  .filter((name) => /^v\d+\.\d+\.\d+$/.test(name))
  .sort((a, b) => a.localeCompare(b, undefined, { numeric: true }));
if (versions.length === 0) {
  throw new Error('chatbot version tree not found');
}
const file = path.join(root, 'zc_plugins', 'SeekmodoAiChatbot', versions[versions.length - 1], 'admin', 'includes', 'js', 'seekmodo_ai_chatbot_console.js');
const src = fs.readFileSync(file, 'utf8');
const start = src.indexOf('  function escapeHtml');
const end = src.indexOf('  function initialsFor');
if (start < 0 || end < 0 || end <= start) {
  throw new Error('markdown helper block not found');
}
const context = {};
vm.createContext(context);
vm.runInContext(`${src.slice(start, end)}\nthis.formatMessageMarkdown = formatMessageMarkdown;`, context);

function check(ok, label) {
  if (!ok) {
    throw new Error(`FAIL: ${label}`);
  }
  console.log(`PASS ${label}`);
}

let html = context.formatMessageMarkdown('![x" onmouseover="alert(1)](https://example.com/a.png)');
check(html.includes('alt="x&quot; onmouseover=&quot;alert(1)"'), 'image alt quotes are entity-encoded');
check(!html.includes('onmouseover="alert'), 'no executable injected mouseover attribute');
check(!html.includes('onerror='), 'no inline event handler emitted');

html = context.formatMessageMarkdown('[<img src=x onerror=alert(1)>](https://example.com/?a=1&b=2)');
check(html.includes('&lt;img src=x onerror=alert(1)&gt;'), 'link label HTML is escaped');
check(html.includes('href="https://example.com/?a=1&amp;b=2"'), 'query ampersand is attribute-encoded once');
check(!html.includes('<img src=x'), 'link label cannot inject an image tag');

html = context.formatMessageMarkdown('[click](javascript:alert(1)) and **bold**');
check(!html.includes('href="javascript:'), 'javascript URL is not linked');
check(html.includes('<strong>bold</strong>'), 'bold markdown still renders');

html = context.formatMessageMarkdown('before <script>alert(1)</script> after');
check(!html.includes('<script>'), 'raw script tags are escaped');
check(html.includes('&lt;script&gt;'), 'script text remains visible escaped');

console.log('OK: chat console markdown rendering');
