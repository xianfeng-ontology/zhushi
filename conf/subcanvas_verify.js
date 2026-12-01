/* 2026-11-24：数据转换独立画布（容器入口 + 自动迁移 + 子图序列化）DOM 桩专项 */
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
  Object.defineProperty(o, 'id', {
    get: function () { return _id; },
    set: function (v) { _id = v; els[v] = o; }
  });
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
var winHandlers = {};
global.window = {
  addEventListener: function (t, fn) { (winHandlers[t] = winHandlers[t] || []).push(fn); },
  fire: function (t, e) { (winHandlers[t] || []).forEach(function (fn) { fn(e); }); },
  toast: function () {}, confirm: function () { return true; }, alert: function () {}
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

// 旧四页签配置：迁移预期 = 1 输入 + 3 算子 + 1 输出 = 5 节点，4 条链边
var legacyConfig = {
  source: { kind: 'dataset', datasetType: '内置数据集', dataset: 't', datasetRows: [] },
  operators: [
    { type: 'join', name: '关联', enabled: true, config: { input: 'r', type: 'left' } },
    { type: 'value_replace', name: '值替换', enabled: true, config: { fieldRules: [] } },
    { type: 'filter', name: '过滤', enabled: true, config: { logic: 'AND', items: [] } }
  ],
  outputs: [{ name: 'out', type: 'db', branch: '', config: { table: 't_out' } }]
};
D.loadSteps([{ seq: 1, type: 'data_transform', name: '数据转换', config: legacyConfig }]);
var html = byId('dagNodes').innerHTML;
var mm = /data-id="([^"]+)"[\s\S]{0,320}?<span class="nt">1\. /.exec(html);
var nodeId = mm ? mm[1] : null;
ck('U01 主画布仍可识别数据转换容器节点', !!nodeId);

// 迁移函数本身：不改变已有 graph
var probe = { graph: { nodes: [{ seq: 1, type: 'comment', name: 'x', config: {} }], edges: [] } };
ck('U02 已有 graph 不重复迁移', D.subCanvas.migrate(probe) === false && probe.graph.nodes.length === 1);

ck('U03 双击入口与按钮均可用', typeof D.subCanvas.open === 'function' && /进入算子画布/.test(byId('dagProps').innerHTML) === false);
D.subCanvas.open(nodeId);
ck('U04 打开后生成独立画布覆盖层', !!els.fdlSubCanvas && D.subCanvas.active() === true);
var pal = byId('fdlSubPalette').innerHTML;
ck('U05 左侧算子库含 FDL 六分组与关键算子',
  /数据输入/.test(pal) && /数据输出/.test(pal) && /连接/.test(pal) && /转换/.test(pal) &&
  /分发 \/ 其他/.test(pal) && /值替换/.test(pal) && /数据关联/.test(pal) && /数据比对/.test(pal) && /上下合并/.test(pal));

var g0 = D.subCanvas.graph();
ck('U06 旧配置打开时自动迁移为线性子图', g0.nodes.length === 5 && g0.edges.length === 4,
  JSON.stringify({ n: g0.nodes.length, e: g0.edges.length }));
ck('U07 迁移顺序为 输入→算子→输出',
  g0.nodes.map(function (n) { return n.type; }).join(',') ===
  'input_dataset,join,value_replace,filter,out_db', JSON.stringify(g0.nodes.map(function (n) { return n.type; })));
ck('U08 主画布 _ui 未被子图连线污染', D.exportSteps()[0].config._ui.edges.length === 0,
  JSON.stringify(D.exportSteps()[0].config._ui.edges));

var beforeNodes = D.subCanvas.nodes().length, beforeEdges = D.subCanvas.edges().length;
var added = D.subCanvas.add('out_param', 300, 120);
ck('U09 拖入/点击新增算子', !!added && D.subCanvas.nodes().length === beforeNodes + 1);
var linked = D.subCanvas.link(g0.nodes[3].seq, added.seq);
ck('U10 端口连线生成子图边', !!linked && D.subCanvas.edges().length === beforeEdges + 1);
ck('U11 成环连线被拒绝', D.subCanvas.link(added.seq, g0.nodes[3].seq) === null);
var g1 = D.subCanvas.graph();
ck('U12 子图写回 config.graph', g1.nodes.length === beforeNodes + 1 && g1.edges.length === beforeEdges + 1,
  JSON.stringify({ n: g1.nodes.length, e: g1.edges.length }));

// 结构化配置面板：选中值替换节点
var vr = D.subCanvas.nodes().filter(function (n) { return n.type === 'value_replace'; })[0];
D.subCanvas.select(vr ? vr.id : null);
var drawer = D.subCanvas.drawerHtml();
ck('U13 值替换在独立画布中单独配置', /值替换设置/.test(drawer) && /vr-group-add/.test(drawer));
byId('fdlSubProps').fire('click', { target: { getAttribute: function (k) {
  return k === 'data-sub-act' ? 'vr-group-add' : null;
} } });
var drawer2 = D.subCanvas.drawerHtml();
ck('U13b 新增字段组出现结构化配置控件', /data-op-struct="0"/.test(drawer2) && /待替换字段/.test(drawer2));
D.subCanvas.select(g0.nodes[0].seq);
ck('U14 输入算子复用来源四态配置', /数据来源类型/.test(D.subCanvas.drawerHtml()) && /数据预览/.test(D.subCanvas.drawerHtml()));

// 删除与导出往返
D.subCanvas.select(added.id);
D.subCanvas.remove();
ck('U15 删除算子同时清理关联边', D.subCanvas.nodes().length === beforeNodes && D.subCanvas.edges().length === beforeEdges);
var exported = D.exportSteps();
D.loadSteps(exported);
var html2 = byId('dagNodes').innerHTML;
var mm2 = /data-id="([^"]+)"[\s\S]{0,320}?<span class="nt">1\. /.exec(html2);
D.subCanvas.open(mm2 ? mm2[1] : nodeId);
var g2 = D.subCanvas.graph();
ck('U16 导出/载入后子图往返一致', g2.nodes.length === beforeNodes && g2.edges.length === beforeEdges,
  JSON.stringify({ n: g2.nodes.length, e: g2.edges.length }));
ck('U17 载入后 _subUi 坐标保留', Object.keys((D.exportSteps()[0].config._subUi || {}).pos || {}).length === beforeNodes);
D.subCanvas.close();
ck('U18 返回主画布并保留子图', D.subCanvas.active() === false && els.fdlSubCanvas.style.display === 'none' &&
  D.exportSteps()[0].config.graph.nodes.length === beforeNodes);

var src = fs.readFileSync(jsPath, 'utf8');
ck('U19 入口为双击容器（非虚拟桌面）', /layer\.addEventListener\('dblclick'/.test(src) &&
  /openSubCanvas\(n\.id\)/.test(src));
ck('U20 子图不写入主画布 body', /config\.graph\s*=/.test(src) && /config\._subUi\s*=/.test(src) &&
  !/isContainer\(n\)\)\s*\{\s*cfg\.body[\s\S]{0,80}graph/.test(src));

console.log('\n结果: ' + pass + ' passed, ' + fail + ' failed');
process.exit(fail === 0 ? 0 : 1);
