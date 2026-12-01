/* 2026-11-24：画布连线体验专项验证（Node，无浏览器依赖）
 * 真实触发 dag-designer.js 注册的 mousedown/mousemove/mouseup/click 处理器，
 * 验证端口拖拽连线、点选模式、合法性拦截、命中区/箭头渲染与表单式连线管理。
 */
'use strict';
var fs = require('fs');
var path = require('path');
var vm = require('vm');
var pass = 0, fail = 0, toasts = [];
function ck(name, ok, extra) {
  if (ok) { pass++; console.log('OK   ' + name); }
  else { fail++; console.log('FAIL ' + name + (extra ? ' :: ' + extra : '')); }
}
function realClassList() {
  var set = {};
  return {
    add: function (c) { set[c] = 1; },
    remove: function (c) { delete set[c]; },
    toggle: function (c, on) { if (on === undefined) on = !set[c]; if (on) set[c] = 1; else delete set[c]; },
    contains: function (c) { return !!set[c]; }
  };
}
function el(id) {
  var handlers = {};
  return {
    id: id, style: {}, textContent: '', value: '', innerHTML: '',
    scrollLeft: 0, scrollTop: 0, classList: realClassList(),
    addEventListener: function (t, fn) { (handlers[t] = handlers[t] || []).push(fn); },
    fire: function (t, e) { (handlers[t] || []).forEach(function (fn) { fn(e); }); },
    querySelectorAll: function () { return []; },
    getBoundingClientRect: function () { return { left: 0, top: 0, width: 4000, height: 2200 }; },
    getAttribute: function () { return null; },
    setAttribute: function () {},
    appendChild: function () {}, removeChild: function () {}, focus: function () {}
  };
}
var els = {};
function byId(id) { if (!els[id]) els[id] = el(id); return els[id]; }
var winHandlers = {};
global.window = {
  addEventListener: function (t, fn) { (winHandlers[t] = winHandlers[t] || []).push(fn); },
  fire: function (t, e) { (winHandlers[t] || []).forEach(function (fn) { fn(e); }); },
  toast: function (m) { toasts.push(String(m)); },
  confirm: function () { return true; }, alert: function () {}
};
global.document = {
  readyState: 'loading', getElementById: byId,
  querySelectorAll: function () { return []; },
  createElement: function () { return el('tmp'); },
  addEventListener: function () {}, body: el('body')
};
global.fetch = function () { return Promise.reject(new Error('offline test')); };

var jsPath = path.join(__dirname, '..', 'assets', 'dag-designer.js');
var src = fs.readFileSync(jsPath, 'utf8');
vm.runInThisContext(src, { filename: jsPath });
var D = global.window.DAGDesigner;
D.init();

// 静态契约：入口、命中区、双向端口与取消键必须存在
ck('脚本提供连线入口 API', !!(D.links && D.links.add && D.links.can && D.links.managerHtml));
ck('连线含透明命中区与三态箭头', /class="edge-hit"/.test(src) &&
  /dagArrowAlways/.test(src) && /dagArrowSuccess/.test(src) && /dagArrowFailure/.test(src));
ck('支持入/出双向端口与 Esc 取消', /class="port in"/.test(src) && /class="port out"/.test(src) && /'Escape'/.test(src));
ck('端口按下时不再重绘节点 DOM', /propsHtml\(\); renderEdges\(\);/.test(src) &&
  !/if \(port\) \{ linkSource = id/.test(src));
var css = fs.readFileSync(path.join(__dirname, '..', 'assets', 'dag-designer.css'), 'utf8');
ck('三态中文标签与切换按钮存在', /无条件执行/.test(src) && /成功时执行/.test(src) &&
  /失败时执行/.test(src) && /data-act="edge-cond"/.test(src));
ck('三态线型在样式表中区分', /g\.cond-always/.test(css) && /g\.cond-success/.test(css) &&
  /g\.cond-failure/.test(css) && /stroke-dasharray:8 5/.test(css));
ck('Del/Backspace 删除与输入焦点保护', /e\.key === 'Delete'/.test(src) &&
  /e\.key === 'Backspace'/.test(src) && /isContentEditable/.test(src));

// 三个顶层节点 + 一个循环容器（内含一个子节点）
D.loadSteps([
  { seq: 1, type: 'param_assignment', name: '取数', config: { _ui: { x: 80, y: 80 }, source: { kind: 'db' }, outputs: [] } },
  { seq: 2, type: 'script', name: '清洗', config: { _ui: { x: 360, y: 80 }, code: 'return rows;' } },
  { seq: 3, type: 'script', name: '输出', config: { _ui: { x: 640, y: 80 }, code: 'return rows;' } },
  { seq: 4, type: 'loop', name: '循环体', config: { _ui: { x: 80, y: 260, w: 470, h: 250 }, source: { params: [] }, body: [
    { seq: 5, type: 'script', name: '子脚本', config: { _ui: { x: 20, y: 60, parent: 4 }, code: 'return rows;' } }
  ] } }
]);
function idBySeq(seq) {
  var m = new RegExp('data-id="([^"]+)"[\\s\\S]{0,320}?<span class="nt">' + seq + '\\. ').exec(byId('dagNodes').innerHTML);
  return m ? m[1] : null;
}
var id1 = idBySeq(1), id2 = idBySeq(2), id3 = idBySeq(3), id4 = idBySeq(4), id5 = idBySeq(5);
ck('测试节点 id 均可解析', !!(id1 && id2 && id3 && id4 && id5),
  [id1, id2, id3, id4, id5].join(','));

function nodeEl(id) {
  var e = el('node-' + id);
  e.getAttribute = function (k) { return k === 'data-id' ? id : null; };
  return e;
}
function portEvent(id, dir, x, y) {
  var port = el('port-' + dir);
  port.classList.add('port'); port.classList.add(dir);
  var nEl = nodeEl(id);
  port.closest = function (sel) {
    if (sel === '.port') return port;
    if (sel === '.dag-node') return nEl;
    if (sel === '[data-resize]') return null;
    return null;
  };
  return { target: port, clientX: x, clientY: y, preventDefault: function () {}, stopPropagation: function () {} };
}
function clickEvent(id) {
  var nEl = nodeEl(id);
  return { target: { closest: function (sel) { return sel === '.dag-node' ? nEl : null; } },
           preventDefault: function () {}, stopPropagation: function () {} };
}
function move(x, y) { window.fire('mousemove', { clientX: x, clientY: y, preventDefault: function () {} }); }
function up(x, y) { window.fire('mouseup', { clientX: x, clientY: y, preventDefault: function () {} }); }
// 节点中心：非容器 x + 77 / y + 29；容器 x + w/2 / y + 15
function center(seq) {
  if (seq === 4) return { x: 80 + 235, y: 260 + 15 };
  if (seq === 5) return { x: 80 + 20 + 77, y: 260 + 30 + 60 + 29 };
  return { x: ({ 1: 80, 2: 360, 3: 640 })[seq] + 77, y: 109 };
}
var seqById = {};
[id1, id2, id3, id4, id5].forEach(function (id, i) { seqById[id] = i + 1; });
function drag(fromId, dir, toSeq) {
  var p = center(seqById[fromId]);
  byId('dagNodes').fire('mousedown', portEvent(fromId, dir, p.x, p.y));
  var q = center(toSeq);
  move(q.x, q.y); up(q.x, q.y);
}

// 1) 出端口拖到下游节点 → 建立连线
drag(id1, 'out', 2);
var list = D.links.list();
ck('拖拽出端口建立 A→B 连线', list.length === 1 &&
  list[0].from === id1 && list[0].to === id2, JSON.stringify(list));
ck('连线渲染含命中区/箭头/defs', /edge-hit/.test(byId('dagEdges').innerHTML) &&
  /marker id="dagArrowAlways"/.test(byId('dagEdges').innerHTML) && /edge-line/.test(byId('dagEdges').innerHTML));

// 2) 拖拽悬停时显示橡皮筋预览
var st = center(1), en = center(3);
byId('dagNodes').fire('mousedown', portEvent(id1, 'out', st.x, st.y));
move(en.x, en.y);
ck('拖拽中出现橡皮筋预览', /class="edge-ghost/.test(byId('dagEdges').innerHTML));
ck('合法目标悬停提示节点名', /松手连接到「输出」/.test(byId('dagStatus').textContent),
  byId('dagStatus').textContent);
up(en.x, en.y);
ck('拖拽到下游 C 建立 A→C', D.links.list().length === 2);

// 3) 重复连线 / 成环 / 跨循环体均被拒绝
toasts = []; drag(id1, 'out', 2);
ck('重复连线被拒绝', D.links.list().length === 2 && /已存在/.test(toasts.join('|')), toasts.join('|'));
toasts = []; drag(id2, 'out', 1);
ck('成环连线被拒绝', D.links.list().length === 2 && /会形成环/.test(toasts.join('|')), toasts.join('|'));
toasts = [];
var childC = center(5);
byId('dagNodes').fire('mousedown', portEvent(id5, 'out', childC.x, childC.y));
var topC = center(1);
move(topC.x, topC.y); up(topC.x, topC.y);
ck('跨循环体连线被拒绝', D.links.list().length === 2 && /独立子流程/.test(toasts.join('|')), toasts.join('|'));

// 4) 入端口反向拖拽：从 B 的入端口拖到 C → C→B
drag(id2, 'in', 3);
list = D.links.list();
ck('拖拽入端口建立 C→B', list.length === 3 &&
  list[list.length - 1].from === id3 && list[list.length - 1].to === id2, JSON.stringify(list));

// 5) 单击端口进入点选模式（验证不再因重绘丢 click）
var a = center(1);
byId('dagNodes').fire('mousedown', portEvent(id3, 'out', a.x, a.y));
up(a.x, a.y);
byId('dagNodes').fire('click', clickEvent(id2));
ck('单击端口→点选目标可连线', D.links.list().length === 3 && /已存在/.test(toasts.join('|')),
  toasts.join('|'));
// 删一条后用点选模式重建，确认真的新增
var e3 = D.links.list()[2];
D.links.remove(e3.id);
byId('dagNodes').fire('mousedown', portEvent(id3, 'out', a.x, a.y));
up(a.x, a.y);
byId('dagNodes').fire('click', clickEvent(id2));
ck('点选模式新增连线成功', D.links.list().some(function (e) { return e.from === id3 && e.to === id2; }));

// 6) 表单式连线管理
D.links.setManager(true);
var mgr = byId('dagProps').innerHTML;
ck('连线管理面板渲染新增行与编辑表', /data-act="lm-add"/.test(mgr) &&
  /data-act="lm-edit"/.test(mgr) && /连线管理/.test(mgr));
ck('连线管理选项按循环体作用域标注', /顶层/.test(mgr) && /子流程/.test(mgr));
function inputEvt(attrs, value) {
  return { target: {
    value: value, checked: !!value,
    getAttribute: function (k) { return Object.prototype.hasOwnProperty.call(attrs, k) ? attrs[k] : null; }
  } };
}
var first = D.links.list()[0];
byId('dagProps').fire('input', inputEvt({ 'data-act': 'lm-label', 'data-edge': first.id }, '主链路'));
ck('管理面板可改连线标签', D.links.list()[0].label === '主链路');
byId('dagProps').fire('input', inputEvt({ 'data-act': 'lm-condition', 'data-edge': first.id }, 'ON_FAILURE'));
ck('管理面板可改执行条件', D.links.list()[0].condition === 'ON_FAILURE');
byId('dagProps').fire('input', inputEvt({ 'data-act': 'lm-enabled', 'data-edge': first.id }, false));
ck('管理面板可禁用连线', D.links.list()[0].enabled === false);
// 改接：把 A→C 终点改成 B（若已存在应拒绝并回滚）
var ac = D.links.list().find(function (e) { return e.from === id1 && e.to === id3; });
toasts = [];
if (ac) byId('dagProps').fire('input', inputEvt({ 'data-act': 'lm-edit', 'data-edge': ac.id, 'data-field': 'to' }, id2));
ck('改接终点遇重复连线被拒绝', !ac || ac.to === id3 || /已存在/.test(toasts.join('|')), toasts.join('|'));

// 7) 序列化：连线随 depends_on 与 _ui.edges 落盘并可在重载后保留
var exported = D.exportSteps();
var top2 = exported.find(function (s) { return s.seq === 2; });
ck('连线写入 depends_on', !!(top2 && Array.isArray(top2.depends_on) && top2.depends_on.length > 0),
  JSON.stringify(top2 && top2.depends_on));
ck('连线写入 _ui.edges', !!(top2 && Array.isArray(top2.config._ui.edges) && top2.config._ui.edges.length > 0));
var countBefore = D.links.list().length;
D.loadSteps(JSON.parse(JSON.stringify(exported)));
// loadSteps 重建节点 id，后续测试必须用重载后的 id
var id3Reloaded = idBySeq(3);
ck('导出重载后连线数量保持', D.links.list().length === countBefore,
  countBefore + ' -> ' + D.links.list().length);

// 8) 点击连线设置三态，画布线型随状态切换
function selectEdge(id) {
  byId('dagEdges').fire('click', { target: { closest: function (sel) {
    if (sel === '[data-id]') { return { getAttribute: function () { return id; } }; }
    return null;
  } }, stopPropagation: function () {} });
}
function condButton(cond) {
  return { target: { closest: function (sel) {
    if (sel === 'button, .dag-tab') {
      return { getAttribute: function (k) {
        if (k === 'data-act') return 'edge-cond';
        if (k === 'data-cond') return cond;
        return null;
      } };
    }
    return null;
  } } };
}
var pick = D.links.list()[0];
selectEdge(pick.id);
var propsHtmlNow = byId('dagProps').innerHTML;
ck('点线后显示三态切换按钮', /无条件执行/.test(propsHtmlNow) &&
  /成功时执行/.test(propsHtmlNow) && /失败时执行/.test(propsHtmlNow));
byId('dagProps').fire('click', condButton('ON_FAILURE'));
ck('点击设置为失败时执行', D.links.list()[0].condition === 'ON_FAILURE');
ck('失败态渲染红虚线与专属箭头', /cond-failure/.test(byId('dagEdges').innerHTML) &&
  /dagArrowFailure/.test(byId('dagEdges').innerHTML));
byId('dagProps').fire('click', condButton('ALWAYS'));
ck('点击设置为无条件执行', D.links.list()[0].condition === 'ALWAYS');
ck('无条件态渲染蓝实线与专属箭头', /cond-always/.test(byId('dagEdges').innerHTML) &&
  /dagArrowAlways/.test(byId('dagEdges').innerHTML));
byId('dagProps').fire('click', condButton('ON_SUCCESS'));
ck('点击设置为成功时执行', D.links.list()[0].condition === 'ON_SUCCESS' &&
  /cond-success/.test(byId('dagEdges').innerHTML));

// 9) Del / Backspace 删除选中连线与节点，输入焦点下不劫持
var beforeKey = D.links.list().length;
selectEdge(D.links.list()[0].id);
window.fire('keydown', { key: 'Backspace', target: { tagName: 'INPUT' }, preventDefault: function () {} });
ck('输入框内 Backspace 不误删连线', D.links.list().length === beforeKey);
window.fire('keydown', { key: 'Delete', target: { tagName: 'BODY' }, preventDefault: function () {} });
ck('Del 删除选中连线', D.links.list().length === beforeKey - 1);
byId('dagNodes').fire('click', clickEvent(id3Reloaded));
var nodesBefore = D.exportSteps().length;
window.fire('keydown', { key: 'Backspace', target: { tagName: 'BODY' }, preventDefault: function () {} });
ck('Backspace 删除选中节点', D.exportSteps().length === nodesBefore - 1,
  nodesBefore + ' -> ' + D.exportSteps().length);

console.log('RESULT ' + pass + '/' + (pass + fail));
process.exit(fail ? 1 : 0);
