/* 2026-11-24：数据转换「双击进入画布」失效修复专项（DOM 桩，模拟真实事件序列） */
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
    toggle: function (c, on) { if (on === undefined) { s[c] ? delete s[c] : (s[c] = 1); } else { on ? (s[c] = 1) : delete s[c]; } },
    contains: function (c) { return !!s[c]; } };
}
var els = {};
function el(id) {
  var handlers = {}, _id = id, _html = '';
  var o = { style: {}, textContent: '', value: '', checked: false,
    scrollLeft: 0, scrollTop: 0, classList: classList(),
    addEventListener: function (t, fn) { (handlers[t] = handlers[t] || []).push(fn); },
    fire: function (t, e) { (handlers[t] || []).forEach(function (fn) { fn(e); }); },
    hasHandler: function (t) { return (handlers[t] || []).length; },
    querySelectorAll: function () { return []; }, querySelector: function () { return null; },
    getBoundingClientRect: function () { return { left: 0, top: 0, width: 2400, height: 1400 }; },
    getAttribute: function () { return null; }, setAttribute: function () {},
    appendChild: function () {}, removeChild: function () {}, closest: function () { return null; } };
  Object.defineProperty(o, 'id', { get: function () { return _id; }, set: function (v) { _id = v; els[v] = o; } });
  Object.defineProperty(o, 'innerHTML', {
    get: function () { return _html; },
    set: function (v) {
      _html = String(v);
      var re = /id="([^"]+)"/g, m;
      while ((m = re.exec(_html))) { if (!els[m[1]]) { els[m[1]] = el(m[1]); } }
    }
  });
  return o;
}
function byId(id) { return els[id] || null; }
['dagPalette', 'dagNodes', 'dagEdges', 'dagProps', 'dagCanvas', 'dagStatus',
 'dagInspectorHint', 't-steps', 't-code', 't-name', 't-sid'].forEach(function (id) { els[id] = el(id); });
global.window = {
  addEventListener: function () {}, toast: function () {},
  confirm: function () { return true; }, alert: function () {}
};
global.document = { readyState: 'loading', getElementById: byId,
  querySelectorAll: function () { return []; },
  createElement: function () { return el('tmp'); },
  addEventListener: function () {}, body: el('body') };
global.fetch = function () { return Promise.reject(new Error('offline test')); };
var jsPath = path.join(__dirname, '..', 'assets', 'dag-designer.js');
vm.runInThisContext(fs.readFileSync(jsPath, 'utf8'), { filename: jsPath });
var D = global.window.DAGDesigner;
D.init();
D.loadSteps([
  { seq: 1, type: 'data_transform', name: '数据转换', config: {} },
  { seq: 2, type: 'filter', name: '过滤', config: { logic: 'AND', items: [] } }
]);

var ids = [], re = /data-id="([^"]+)"/g, m;
while ((m = re.exec(byId('dagNodes').innerHTML))) { if (ids.indexOf(m[1]) < 0) { ids.push(m[1]); } }
var dtId = ids[0], filterId = ids[1];
ck('B00 节点库渲染出数据转换与过滤节点', !!dtId && !!filterId, JSON.stringify(ids));
ck('B01 节点上出现可见的进入画布按钮', /data-dt-open="1"/.test(byId('dagNodes').innerHTML));

function target(id, detail, isBtn) {
  return {
    detail: detail || 1, clientX: 120, clientY: 80,
    preventDefault: function () {}, stopPropagation: function () {},
    target: {
      closest: function (sel) {
        if (sel === '.dag-node') return { getAttribute: function (k) { return k === 'data-id' ? id : null; } };
        if (sel === '.port') return null;
        if (sel === '[data-dt-open]') return isBtn ? {} : null;
        return null;
      }
    }
  };
}
function fireMouse(id, detail, isBtn) { byId('dagNodes').fire('mousedown', target(id, detail, isBtn)); }
function fireClick(id) { byId('dagNodes').fire('click', target(id, 1, false)); }
function reset() { if (D.subCanvas.active()) { D.subCanvas.close(); } }

// 路径一：原生双击 detail=2（mousedown 阶段拦截，绕开 click render 造成的 DOM 替换）
reset(); fireMouse(dtId, 2, false);
ck('B02 mousedown detail=2 直接进入子画布', D.subCanvas.active() === true);
reset();

// 路径二：连续两次单击（浏览器不派发 dblclick 时的兜底）
fireClick(dtId);
ck('B03 第一次单击仅选中，不打开', D.subCanvas.active() === false);
fireClick(dtId);
ck('B04 600ms 内第二次单击打开子画布', D.subCanvas.active() === true);
reset();

// 路径三：节点右上角可见按钮
fireMouse(dtId, 1, true);
ck('B05 点击⤢按钮进入子画布', D.subCanvas.active() === true);
reset();

// 路径四：属性面板按钮（沿用既有 API）
D.subCanvas.open(dtId);
ck('B06 属性面板入口仍可用', D.subCanvas.active() === true);
var gBefore = D.subCanvas.graph().nodes.length;
D.subCanvas.add('comment', 200, 200);
var gAdded = D.subCanvas.graph().nodes.length;
fireMouse(dtId, 2, false); fireClick(dtId); fireMouse(dtId, 1, true);
ck('B07 多路径重复触发幂等，不重置已编辑子图', D.subCanvas.active() === true
  && D.subCanvas.graph().nodes.length === gAdded && gAdded === gBefore + 1,
  JSON.stringify({ before: gBefore, added: gAdded, now: D.subCanvas.graph().nodes.length }));
reset();

// 非数据转换节点双击不得误入
fireMouse(filterId, 2, false); fireClick(filterId); fireClick(filterId);
ck('B08 普通节点双击不打开子画布', D.subCanvas.active() === false);

// 防缓存：两个入口页的 JS/CSS 均带文件时间戳
var pages = ['routes/fdl_console_page.php', 'routes/timed_task_page.php'];
var cacheOk = pages.every(function (p) {
  var s = fs.readFileSync(path.join(__dirname, '..', p), 'utf8');
  return /dag-designer\.css\?v=<\?php/.test(s) && /dag-designer\.js\?v=<\?php/.test(s)
    && /filemtime\(__DIR__/.test(s);
});
ck('B09 JS/CSS 引用带 mtime 版本号，避免旧缓存', cacheOk);

// 源码守卫：双击拦截必须发生在 mousedown，且 click 兜底仍在
var js = fs.readFileSync(jsPath, 'utf8');
var iDown = js.indexOf("layer.addEventListener('mousedown'");
var iDetail = js.indexOf('Number(e.detail) >= 2');
var iDbl = js.indexOf("layer.addEventListener('dblclick'");
var iClick = js.indexOf("lastTransformClick = { id: id, t: now }");
ck('B10 双击拦截位于 mousedown 且保留 click 兜底与 dblclick',
  iDown >= 0 && iDetail > iDown && iClick > iDown && iDbl > iDown,
  JSON.stringify({ down: iDown, detail: iDetail, click: iClick, dbl: iDbl }));

console.log('\n通过 ' + pass + ' / ' + (pass + fail));
process.exit(fail ? 1 : 0);
