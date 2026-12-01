/* 2026-11-24：SQL 脚本节点画布配置专项（Node DOM 桩驱动真实事件处理器） */
'use strict';
var fs = require('fs'), path = require('path'), vm = require('vm');
var pass = 0, fail = 0;
function ck(name, ok, extra) {
  if (ok) { pass++; console.log('OK   ' + name); }
  else { fail++; console.log('FAIL ' + name + (extra ? ' :: ' + extra : '')); }
}
function classList() {
  var s = {};
  return { add: function (c) { s[c] = 1; }, remove: function (c) { delete s[c]; },
    toggle: function (c) { s[c] ? delete s[c] : (s[c] = 1); }, contains: function (c) { return !!s[c]; } };
}
function el(id) {
  var handlers = {};
  return { id: id, style: {}, textContent: '', value: '', innerHTML: '',
    scrollLeft: 0, scrollTop: 0, classList: classList(),
    addEventListener: function (t, fn) { (handlers[t] = handlers[t] || []).push(fn); },
    fire: function (t, e) { (handlers[t] || []).forEach(function (fn) { fn(e); }); },
    querySelectorAll: function () { return []; },
    getBoundingClientRect: function () { return { left: 0, top: 0, width: 4000, height: 2200 }; },
    getAttribute: function () { return null; }, setAttribute: function () {},
    appendChild: function () {}, removeChild: function () {} };
}
var els = {};
function byId(id) { if (!els[id]) els[id] = el(id); return els[id]; }
var winHandlers = {};
global.window = {
  addEventListener: function (t, fn) { (winHandlers[t] = winHandlers[t] || []).push(fn); },
  fire: function (t, e) { (winHandlers[t] || []).forEach(function (fn) { fn(e); }); },
  toast: function () {}, confirm: function () { return true; }, alert: function () {}
};
global.document = { readyState: 'loading', getElementById: byId,
  querySelectorAll: function () { return []; }, createElement: function () { return el('tmp'); },
  addEventListener: function () {}, body: el('body') };
global.fetch = function () { return Promise.reject(new Error('offline test')); };
var jsPath = path.join(__dirname, '..', 'assets', 'dag-designer.js');
var src = fs.readFileSync(jsPath, 'utf8');
vm.runInThisContext(src, { filename: jsPath });
var D = global.window.DAGDesigner;
D.init();

ck('暴露 SQL 节点入口', !!(D.sqlNode && D.sqlNode.setSources && D.sqlNode.html));
ck('默认试运行端点正确', D.sqlNode.previewUrl() === '/api/fdl/sql/preview');
D.configure({ previewSqlUrl: '/api/custom/sql/preview', extraPayload: { flow_code: 'F_SQL' } });
ck('端点可被 GF06 覆盖', D.sqlNode.previewUrl() === '/api/custom/sql/preview');

D.loadSteps([
  { seq: 1, type: 'sql_script', name: 'SQL执行', config: { connection: '', sql: 'select 1', sql_type: 'singleSql' } },
  { seq: 2, type: 'script', name: '后续', config: { code: 'return rows;' } }
]);
var html = byId('dagNodes').innerHTML;
var m = /data-id="([^"]+)"[\s\S]{0,320}?<span class="nt">1\. /.exec(html);
var nodeId = m ? m[1] : null;
ck('画布解析出 SQL 节点', !!nodeId);

// 注入数据源列表（其中 restful 应被过滤）
D.sqlNode.setSources([
  { code: 'DS_SQLITE', name: '本地库', type: 'db', driver: 'sqlite', status: 'active', config: { path: 'D:/x.db' } },
  { code: 'DS_PG', name: 'ERP库', type: 'db', driver: 'pgsql', status: 'active', config: { host: '10.0.0.1' } },
  { code: 'DS_API', name: '接口源', type: 'api', driver: 'restful', status: 'active', config: {} }
]);
function nodeClick(id) {
  var nEl = el('n' + id);
  nEl.getAttribute = function (k) { return k === 'data-id' ? id : null; };
  return { target: { closest: function (sel) { return sel === '.dag-node' ? nEl : null; } },
    preventDefault: function () {}, stopPropagation: function () {} };
}
byId('dagNodes').fire('click', nodeClick(nodeId));
function tabClick(name) {
  return { target: { closest: function (sel) {
    if (sel === 'button, .dag-tab') { return { getAttribute: function (k) { return k === 'data-tab' ? name : null; } }; }
    return null;
  } } };
}
byId('dagProps').fire('click', tabClick('SQL脚本'));
var props = D.sqlNode.html();
ck('SQL 页签渲染数据源下拉与试运行按钮',
  /data-act="sql-connection"/.test(props) && /data-act="sql-preview"/.test(props));
ck('仅列出可执行 SQL 的数据源', /DS_SQLITE/.test(props) && /DS_PG/.test(props) && !/DS_API/.test(props));
ck('显示写权限与示例 SQL', /allow_write|写权限/.test(props) && /select/i.test(props));

// 选择数据源写入配置
byId('dagProps').fire('input', { target: {
  value: 'DS_PG', checked: false,
  getAttribute: function (k) { return k === 'data-act' ? 'sql-connection' : null; }
} });
var saved = D.exportSteps().find(function (s) { return s.seq === 1; });
ck('选择数据源写入 connection 配置', saved && saved.config.connection === 'DS_PG',
  JSON.stringify(saved && saved.config));
var after = D.sqlNode.html();
ck('切换后展示所选数据源信息', /ERP库/.test(after) && /pgsql/.test(after));

// 序列化兼容：connection 仍是顶层字段，执行层按 code 定位数据源
ck('沿用顶层 connection 契约', !!(saved && saved.config && saved.config.connection === 'DS_PG'));

console.log('RESULT ' + pass + '/' + (pass + fail));
process.exit(fail ? 1 : 0);
