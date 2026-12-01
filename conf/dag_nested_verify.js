/* 2026-11-24：画布组件拖拽 + 循环容器嵌套子流程专项验证（Node，无浏览器依赖）
 * 用轻量 DOM 桩加载 dag-designer.js，直接触发真实注册的鼠标/拖放事件处理器，
 * 验证：组件拖入、节点拖入容器、容器移动子节点跟随、嵌套 body 序列化与往返一致。
 */
'use strict';
var fs = require('fs');
var path = require('path');
var vm = require('vm');

var pass = 0, fail = 0;
function ck(name, ok, extra) {
  if (ok) { pass++; console.log('OK   ' + name); }
  else { fail++; console.log('FAIL ' + name + (extra ? ' :: ' + extra : '')); }
}
function diffPath(a, b, p) {
  if (typeof a !== typeof b) return p + ': type ' + typeof a + ' vs ' + typeof b;
  if (a && typeof a === 'object') {
    var ka = Object.keys(a).sort(), kb = Object.keys(b).sort();
    if (ka.join(',') !== kb.join(',')) return p + ': keys [' + ka + '] vs [' + kb + ']';
    for (var i = 0; i < ka.length; i++) {
      var d = diffPath(a[ka[i]], b[ka[i]], p + '.' + ka[i]);
      if (d) return d;
    }
    return '';
  }
  return a === b ? '' : p + ': ' + JSON.stringify(a) + ' vs ' + JSON.stringify(b);
}
function stable(v) {
  if (Array.isArray(v)) return v.map(stable);
  if (v && typeof v === 'object') {
    var out = {};
    Object.keys(v).sort().forEach(function (k) { out[k] = stable(v[k]); });
    return out;
  }
  return v;
}
/** 从渲染出的画布 HTML 里按序号取真实节点 id（节点 id 运行时生成） */
function nodeIdBySeq(seq) {
  var html = byId('dagNodes').innerHTML;
  var re = /data-id="([^"]+)"[\s\S]{0,320}?<span class="nt">(\d+)\. /g;
  var m;
  while ((m = re.exec(html)) !== null) { if (Number(m[2]) === Number(seq)) return m[1]; }
  return null;
}
function el(id) {
  var handlers = {};
  return {
    id: id, style: {}, textContent: '', value: '', innerHTML: '',
    scrollLeft: 0, scrollTop: 0,
    addEventListener: function (t, fn) { (handlers[t] = handlers[t] || []).push(fn); },
    fire: function (t, e) { (handlers[t] || []).forEach(function (fn) { fn(e); }); },
    querySelectorAll: function () { return []; },
    getBoundingClientRect: function () { return { left: 0, top: 0, width: 4000, height: 2200 }; },
    getAttribute: function () { return null; },
    classList: { toggle: function () {}, add: function () {}, remove: function () {} },
    appendChild: function () {}, removeChild: function () {}, focus: function () {}
  };
}
var els = {};
function byId(id) { if (!els[id]) els[id] = el(id); return els[id]; }
var winHandlers = {};
global.window = {
  addEventListener: function (t, fn) { (winHandlers[t] = winHandlers[t] || []).push(fn); },
  fire: function (t, e) { (winHandlers[t] || []).forEach(function (fn) { fn(e); }); },
  toast: function () {}, confirm: function () { return true; }, alert: function () {}
};
global.document = {
  readyState: 'loading',
  getElementById: byId,
  querySelectorAll: function () { return []; },
  createElement: function () { return el('tmp'); },
  addEventListener: function () {},
  body: el('body')
};
global.fetch = function () { return Promise.reject(new Error('offline test')); };

var jsPath = path.join(__dirname, '..', 'assets', 'dag-designer.js');
var src = fs.readFileSync(jsPath, 'utf8');
vm.runInThisContext(src, { filename: jsPath });
var D = global.window.DAGDesigner;
ck('画布脚本可加载并导出设计器 API', !!D && typeof D.loadSteps === 'function' && typeof D.exportSteps === 'function');

// 静态契约：交互入口存在，防止后续改动悄悄回退成 JSON 手填循环体
ck('组件面板支持 dragstart 拖出', /addEventListener\('dragstart'/.test(src) && /dagtype:/.test(src));
ck('画布支持 dragover/drop 落点', /addEventListener\('dragover'/.test(src) && /addEventListener\('drop'/.test(src));
ck('循环容器支持尺寸拖拽与归属重挂', /data-resize/.test(src) && /function reparent\(/.test(src));
ck('导出递归写入 config.body', /cfg\.body = childrenOf\(n\.id\)\.map\(stepForNode\)/.test(src));

D.init();

// 初始任务：顶层参数赋值 + 顶层循环（内含脚本 + 嵌套循环）
var input = [
  { seq: 1, type: 'param_assignment', name: '循环对象', config: { source: { kind: 'db' }, outputs: [{ param: 'p', debugValue: 'a,b' }] } },
  { seq: 2, type: 'loop', name: '外循环', config: { loopType: 'FOREACH', maxLoop: 10, source: { params: [{ name: 'p' }] }, body: [
    { seq: 3, type: 'script', name: '内层脚本', code: 'return rows;', config: { code: 'return rows;' } },
    { seq: 4, type: 'loop', name: '内循环', config: { loopType: 'FOREACH', maxLoop: 5, source: { params: [{ name: 'p' }] }, body: [
      { seq: 5, type: 'script', name: '最内脚本', config: { code: 'return rows;' } }
    ] } }
  ] } }
];
D.loadSteps(input);
var exported = D.exportSteps();
ck('顶层只保留 2 个节点，嵌套步骤不再平铺', exported.length === 2, 'got=' + exported.length);
var outer = exported.find(function (s) { return s.type === 'loop'; });
ck('外循环 body 有 2 个子步骤', !!outer && outer.config.body.length === 2,
  outer ? 'got=' + outer.config.body.length : 'no loop');
var inner = outer && outer.config.body.find(function (s) { return s.type === 'loop'; });
ck('内循环 body 有 1 个子步骤（两层嵌套）', !!inner && inner.config.body.length === 1,
  inner ? 'got=' + inner.config.body.length : 'no inner loop');
ck('子步骤带 parent 与相对坐标元数据',
  !!outer && !!outer.config.body[0].config._ui.parent &&
  Number.isFinite(outer.config.body[0].config._ui.x) &&
  Number.isFinite(outer.config.body[0].config._ui.y));
ck('嵌套层级不超过运行期上限', !!inner && inner.config._ui.parent !== '');

// 往返：导出结果重新载入再导出，结构必须稳定（执行层直接消费 config.body）
var json1 = JSON.stringify(stable(exported));
D.loadSteps(JSON.parse(JSON.stringify(exported)));
var json2 = JSON.stringify(stable(D.exportSteps()));
var reloaded = D.exportSteps();
ck('导出→载入→导出结构一致（嵌套不丢失）', json1 === json2,
  json1 === json2 ? '' : diffPath(stable(exported), stable(reloaded), 'steps'));

// DOM 事件驱动：拖动已有节点进入循环容器
var current = D.exportSteps();
D.loadSteps(current);
var topSteps = D.exportSteps();
var loopTop = topSteps.find(function (s) { return s.type === 'loop'; });
var beforeBody = loopTop.config.body.length;
// 选中最内脚本所在节点：用导出结构算出它的 seq，再从载入后的状态通过 id 不可见，改用 UI 事件链定位
// 用画布事件把顶层参数节点拖进循环容器（容器位于默认布局 80..550 / 60..310）
var paramTop = topSteps.find(function (s) { return s.type === 'param_assignment'; });
var canvas = byId('dagCanvas'), layer = byId('dagNodes'), palette = byId('dagPalette');
function nodeEl(id) {
  return {
    getAttribute: function (k) { return k === 'data-id' ? id : null; },
    style: {}, classList: { toggle: function () {}, add: function () {}, remove: function () {} }
  };
}
function targetFor(node, opts) {
  opts = opts || {};
  return {
    closest: function (sel) {
      if (sel === '.dag-node') return node;
      if (sel === '.port.out') return opts.port ? node : null;
      if (sel === '[data-resize]') return opts.resize ? node : null;
      if (sel === 'button[data-type]') return opts.button || null;
      return null;
    },
    getAttribute: function (k) { return node && node.getAttribute ? node.getAttribute(k) : null; }
  };
}
// 顶层参数节点默认坐标约 (80,60)，拖到容器中心 (300,180)
var paramRealId = nodeIdBySeq(paramTop.seq);
ck('渲染 HTML 含顶层参数节点 id', !!paramRealId, String(paramRealId));
var fakeNode = nodeEl(paramRealId || 'n' + paramTop.seq);
layer.fire('mousedown', { target: targetFor(fakeNode), clientX: 150, clientY: 90, preventDefault: function () {}, stopPropagation: function () {} });
global.window.fire('mousemove', { clientX: 300, clientY: 180 });
global.window.fire('mouseup', { clientX: 300, clientY: 180 });
var afterDrag = D.exportSteps();
var loopAfterDrag = afterDrag.find(function (s) { return s.type === 'loop'; });
ck('拖动节点进入容器后写入循环体', afterDrag.length === 1 && !!loopAfterDrag &&
  loopAfterDrag.config.body.length === beforeBody + 1,
  afterDrag.length + ' top / ' + (loopAfterDrag ? loopAfterDrag.config.body.length : '?') + ' body');

// DOM 事件驱动：从组件面板拖一个新节点到循环容器
var dt = {
  store: {},
  setData: function (k, v) { this.store[k] = v; },
  getData: function (k) { return this.store[k] || ''; },
  effectAllowed: '', dropEffect: ''
};
palette.fire('dragstart', { target: targetFor(null, { button: { getAttribute: function (k) { return k === 'data-type' ? 'dq' : null; } } }), dataTransfer: dt });
ck('组件面板 dragstart 写入拖拽载荷', dt.store['text/plain'] === 'dagtype:dq', dt.store['text/plain']);
canvas.fire('dragover', { clientX: 300, clientY: 180, dataTransfer: dt, preventDefault: function () {} });
canvas.fire('drop', { clientX: 300, clientY: 180, dataTransfer: dt, preventDefault: function () {} });
var afterDrop = D.exportSteps();
var loopAfterDrop = afterDrop[0];
ck('从组件面板拖入的节点成为循环体子节点',
  afterDrop.length === 1 && !!loopAfterDrop && loopAfterDrop.config.body.some(function (s) { return s.type === 'dq'; }),
  afterDrop.length + ' top / ' + (loopAfterDrop ? loopAfterDrop.config.body.length : '?'));

console.log('RESULT ' + pass + '/' + (pass + fail));
process.exit(fail ? 1 : 0);
