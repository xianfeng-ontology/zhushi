/* 2026-11-24：比对/合并/关联三算子画布结构化配置专项（Node DOM 桩驱动真实事件处理器） */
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
  return { id: id, style: {}, textContent: '', value: '', innerHTML: '', checked: false,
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
vm.runInThisContext(fs.readFileSync(jsPath, 'utf8'), { filename: jsPath });
var D = global.window.DAGDesigner;
D.init();

D.loadSteps([{ seq: 1, type: 'data_transform', name: '数据转换', config: {
  source: { kind: 'dataset', datasetType: '内置数据集', datasetRows: [] },
  operators: [
    { type: 'join', name: '关联', enabled: true, config: { input: 'r', type: 'left' } },
    { type: 'compare', name: '比对', enabled: true, config: { input: 't', pk: ['ID'] } },
    { type: 'union', name: '合并', enabled: true, config: { input: 'm', mode: 'all', mappingMode: 'name' } }
  ]
} }]);
var html = byId('dagNodes').innerHTML;
var mm = /data-id="([^"]+)"[\s\S]{0,320}?<span class="nt">1\. /.exec(html);
var nodeId = mm ? mm[1] : null;
ck('画布解析出数据转换节点', !!nodeId);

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
byId('dagProps').fire('click', tabClick('转换算子'));
var props = byId('dagProps').innerHTML;

ck('三算子均有结构化配置区', (props.match(/class="dag-fields op-struct"/g) || []).length === 3);
ck('关联算子含四种关联方式', /左连接 LEFT/.test(props) && /右连接 RIGHT/.test(props) &&
  /内连接 INNER/.test(props) && /全外连接 FULL/.test(props));
ck('比对算子含互换/返回字段/详情', /互换比对源/.test(props) && /比对表返回字段/.test(props) && /比对详情统计/.test(props));
ck('合并算子含去重/映射方式', /合并去重/.test(props) && /同名映射/.test(props) && /手动映射/.test(props));
var jsSrc = fs.readFileSync(jsPath, 'utf8');
ck('now() 帮助文案已更新', /now\(\)（当次运行时间）/.test(jsSrc));

// 通过结构化控件修改比对算子：开启互换 + detail
function structInput(idx, key, kind, value) {
  return { target: { value: value, checked: kind === 'bool' ? true : false,
    getAttribute: function (k) {
      if (k === 'data-op-struct') return String(idx);
      if (k === 'data-op-key') return key;
      if (k === 'data-op-kind') return kind;
      return null;
    }
  } };
}
byId('dagProps').fire('input', structInput(1, 'swap', 'bool', ''));
byId('dagProps').fire('input', structInput(1, 'detail', 'bool', ''));
byId('dagProps').fire('input', structInput(1, 'fields', 'json', '["sales"]'));
var step = D.exportSteps().find(function (s) { return s.seq === 1; });
var cmp = step.config.operators[1].config;
ck('结构化控件写回比对配置', cmp.swap === true && cmp.detail === true &&
  Array.isArray(cmp.fields) && cmp.fields[0] === 'sales', JSON.stringify(cmp));

// 修改关联算子方式为 right，input 数组
byId('dagProps').fire('input', structInput(0, 'type', 'select', 'right'));
byId('dagProps').fire('input', structInput(0, 'input', 'text', 'a, b'));
step = D.exportSteps().find(function (s) { return s.seq === 1; });
var join = step.config.operators[0].config;
ck('关联方式写入 right', join.type === 'right', JSON.stringify(join));
ck('多表输入逗号拆为数组', Array.isArray(join.input) && join.input.length === 2 &&
  join.input[0] === 'a' && join.input[1] === 'b', JSON.stringify(join.input));

// 修改合并算子映射方式为 custom 并填 columns
byId('dagProps').fire('input', structInput(2, 'mappingMode', 'select', 'custom'));
byId('dagProps').fire('input', structInput(2, 'columns', 'json', '[{"name":"金额","sources":{"m":"amt"}}]'));
step = D.exportSteps().find(function (s) { return s.seq === 1; });
var uni = step.config.operators[2].config;
ck('合并映射方式与手动映射写入', uni.mappingMode === 'custom' && Array.isArray(uni.columns) &&
  uni.columns[0].name === '金额', JSON.stringify(uni));

console.log('RESULT ' + pass + '/' + (pass + fail));
process.exit(fail ? 1 : 0);
