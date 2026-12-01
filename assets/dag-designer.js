/* 铸实 · GF01 数据开发可视化画布（零依赖 vanilla JS） */
(function () {
  'use strict';

  var TYPES = [
    { type: 'extract', name: '数据同步', icon: '⬇', color: '#2563eb', group: '通用' },
    { type: 'data_sync', name: '数据同步(一体)', icon: '⇵', color: '#1d4ed8', group: '通用' },
    { type: 'transform', name: '字段转换(旧)', icon: '⇄', color: '#0891b2', group: '通用' },
    { type: 'data_transform', name: '数据转换', icon: '⟲', color: '#0e7490', group: '通用' },
    { type: 'raw_land', name: '原始层落地', icon: '▤', color: '#7c3aed', group: '通用' },
    { type: 'script', name: '内存脚本', icon: '⌘', color: '#0f766e', group: '脚本' },
    { type: 'sql_script', name: 'SQL脚本(执行)', icon: '⌘', color: '#115e59', group: '脚本' },
    { type: 'param_assignment', name: '参数赋值', icon: '𝒑', color: '#9333ea', group: '流程控制' },
    { type: 'condition', name: '条件分支', icon: '◇', color: '#db2777', group: '流程控制' },
    { type: 'invoke_task', name: '调用任务', icon: '⤴', color: '#4f46e5', group: '流程控制' },
    { type: 'loop', name: '循环容器', icon: '↻', color: '#d97706', group: '流程控制' },
    { type: 'notify', name: '消息通知', icon: '✉', color: '#0e7490', group: '流程控制' },
    { type: 'virtual', name: '虚拟节点', icon: '○', color: '#64748b', group: '流程控制' },
    { type: 'dq', name: '质量断言', icon: '✓', color: '#16a34a', group: '其他' },
    { type: 'clean', name: '清洗规则', icon: '✧', color: '#65a30d', group: '其他' },
    { type: 'diff_sync', name: '比对更新', icon: '≈', color: '#0284c7', group: '其他' },
    { type: 'load', name: '数据装载', icon: '⬆', color: '#dc2626', group: '其他' },
    { type: 'comment', name: '备注说明', icon: '▭', color: '#94a3b8', group: '其他' }
  ];
  /* GF06：端点可配置。默认值与 GF01 完全一致，未 configure 时行为零变化。 */
  var CFG = {
    draftSaveUrl: '/api/fdl/task/draft/save',
    publishUrl: '/api/fdl/task/publish',
    previewParamUrl: '/api/fdl/param/preview',
    previewSyncUrl: '/api/fdl/sync/preview',
    previewTransformUrl: '/api/fdl/transform/preview',
    previewSqlUrl: '/api/fdl/sql/preview',
    extraPayload: null
  };
  function withExtra(obj) {
    try {
      var e = typeof CFG.extraPayload === 'function' ? CFG.extraPayload() : (CFG.extraPayload || {});
      if (e && typeof e === 'object') { Object.keys(e).forEach(function (k) { obj[k] = e[k]; }); }
    } catch (ignore) {}
    return obj;
  }

  var NODE_W = 154, NODE_H = 58;
  var CANVAS_W = 4000, CANVAS_H = 2200;
  // 2026-11-24：循环容器可视化。坐标语义：子节点 ui.x/ui.y 相对父容器内容区（容器自身相对画布）
  var CONTAINER_HEADER = 30, CONTAINER_W = 470, CONTAINER_H = 250;
  var CONTAINER_MIN_W = 320, CONTAINER_MIN_H = 180, MAX_LOOP_DEPTH = 5;
  var nodes = [], edges = [], seqSeed = 0;
  var selectedNode = null, selectedEdge = null, linkSource = null, dragging = null;
  // 2026-11-24 连线体验：linkMode=点选模式，linking=拖拽中橡皮筋，showLinkMgr=表单式连线管理
  var linkMode = null, linking = null, showLinkMgr = false;
  var hoverContainer = null;
  var seqCounter = 1;
  // 连线三态：与 FDL lineCondition 对齐，值不变，中文呈现与线型在画布上区分
  var EDGE_CONDS = [
    { value: 'ALWAYS', label: '无条件执行', cls: 'cond-always', color: '#2563eb', marker: 'dagArrowAlways' },
    { value: 'ON_SUCCESS', label: '成功时执行', cls: 'cond-success', color: '#16a34a', marker: 'dagArrowSuccess' },
    { value: 'ON_FAILURE', label: '失败时执行', cls: 'cond-failure', color: '#dc2626', marker: 'dagArrowFailure' }
  ];
  function edgeCond(v) {
    for (var i = 0; i < EDGE_CONDS.length; i++) { if (EDGE_CONDS[i].value === v) return EDGE_CONDS[i]; }
    return EDGE_CONDS[1];
  }

  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>\"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function clone(o) { return JSON.parse(JSON.stringify(o || {})); }
  // F1-1c-1：嵌套配置读写（source.connection 等），点号分隔；旧扁平字段不受影响
  function getCfg(obj, path) {
    var parts = String(path || '').split('.'); var cur = obj;
    for (var i = 0; i < parts.length; i++) {
      if (cur == null || typeof cur !== 'object') return undefined;
      cur = cur[parts[i]];
    }
    return cur;
  }
  function setCfg(obj, path, val) {
    var parts = String(path || '').split('.'); var cur = obj;
    for (var i = 0; i < parts.length - 1; i++) {
      if (!cur[parts[i]] || typeof cur[parts[i]] !== 'object') cur[parts[i]] = {};
      cur = cur[parts[i]];
    }
    cur[parts[parts.length - 1]] = val;
  }
  function uid(p) { return p + '_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 6); }
  function typeMeta(t) { for (var i = 0; i < TYPES.length; i++) { if (TYPES[i].type === t) return TYPES[i]; } return TYPES[0]; }
  function nodeById(id) { for (var i = 0; i < nodes.length; i++) { if (nodes[i].id === id) return nodes[i]; } return null; }
  function nodeBySeq(seq) { for (var i = 0; i < nodes.length; i++) { if (Number(nodes[i].seq) === Number(seq)) return nodes[i]; } return null; }
  function edgeById(id) { for (var i = 0; i < edges.length; i++) { if (edges[i].id === id) return edges[i]; } return null; }
  function status(msg) { var el = $('dagStatus'); if (el) el.textContent = msg || '就绪'; }

  // ── 2026-11-24：循环容器 / 嵌套子流程辅助 ──
  function isContainer(n) { return !!n && n.type === 'loop'; }
  function childrenOf(id) {
    return nodes.filter(function (n) { return n.parent === id; })
      .sort(function (a, b) { return Number(a.seq) - Number(b.seq); });
  }
  function isDescendant(n, ancestorId) {
    var p = n ? nodeById(n.parent) : null;
    while (p) { if (p.id === ancestorId) return true; p = nodeById(p.parent); }
    return false;
  }
  function depthOf(n) {
    var d = 0, p = n ? nodeById(n.parent) : null;
    while (p) { d++; p = nodeById(p.parent); }
    return d;
  }
  /** 祖先容器累计偏移；子节点坐标为相对父内容区，渲染/连线时换算为画布绝对坐标 */
  function parentOffset(n) {
    var x = 0, y = 0, p = n ? nodeById(n.parent) : null;
    while (p) { x += p.ui.x; y += p.ui.y + CONTAINER_HEADER; p = nodeById(p.parent); }
    return { x: x, y: y };
  }
  function absPos(n) {
    var o = parentOffset(n);
    return { x: n.ui.x + o.x, y: n.ui.y + o.y };
  }
  function nodeSize(n) {
    return isContainer(n)
      ? { w: n.ui.w || CONTAINER_W, h: n.ui.h || CONTAINER_H }
      : { w: NODE_W, h: NODE_H };
  }
  function containerAt(x, y, excludeId) {
    var best = null, bestDepth = -1;
    nodes.forEach(function (n) {
      if (!isContainer(n) || n.id === excludeId || isDescendant(n, excludeId)) return;
      var a = absPos(n), s = nodeSize(n);
      if (x < a.x || x > a.x + s.w || y < a.y || y > a.y + s.h) return;
      var d = depthOf(n);
      if (d > bestDepth) { best = n; bestDepth = d; }
    });
    return best;
  }
  function highlightContainer(c) {
    var id = c ? c.id : '';
    Array.prototype.forEach.call(document.querySelectorAll ? document.querySelectorAll('.dag-container') : [], function (el) {
      if (el.classList) { el.classList.toggle('drop-target', el.getAttribute('data-id') === id); }
    });
  }
  function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, Math.round(v))); }
  function canvasPoint(e) {
    var c = $('dagCanvas');
    var r = c.getBoundingClientRect();
    return { x: e.clientX - r.left + c.scrollLeft, y: e.clientY - r.top + c.scrollTop };
  }
  /** 把节点重新归属到目标循环容器（null=顶层）；保持画布上的绝对位置不变 */
  function reparent(n, target) {
    var oldParent = n.parent ? nodeById(n.parent) : null;
    if ((oldParent ? oldParent.id : '') === (target ? target.id : '')) return false;
    if (target && isDescendant(target, n.id)) { toastMsg('不能把循环容器拖入自己的子流程'); return false; }
    var a = absPos(n);
    n.parent = target ? target.id : null;
    if (target && depthOf(n) >= MAX_LOOP_DEPTH) {
      n.parent = oldParent ? oldParent.id : null;
      toastMsg('循环嵌套最多 ' + MAX_LOOP_DEPTH + ' 层');
      return false;
    }
    var o = parentOffset(n), s = nodeSize(n);
    n.ui.x = a.x - o.x; n.ui.y = a.y - o.y;
    if (target) {
      n.ui.x = clamp(n.ui.x, 6, Math.max(6, target.ui.w - s.w - 6));
      n.ui.y = clamp(n.ui.y, 6, Math.max(6, target.ui.h - s.h - 6));
    } else {
      n.ui.x = clamp(n.ui.x, 0, CANVAS_W - s.w);
      n.ui.y = clamp(n.ui.y, 0, CANVAS_H - s.h);
    }
    render();
    status(target ? ('已移入循环体：' + target.name) : '已移出循环体到顶层');
    return true;
  }
  function removeNodeTree(id) {
    var all = [id].concat(descendantsOf(id));
    nodes = nodes.filter(function (n) { return all.indexOf(n.id) < 0; });
    edges = edges.filter(function (e) { return all.indexOf(e.from) < 0 && all.indexOf(e.to) < 0; });
    if (all.indexOf(selectedNode) >= 0) selectedNode = null;
    if (all.indexOf(linkSource) >= 0) linkSource = null;
    if (linkMode && all.indexOf(linkMode.id) >= 0) linkMode = null;
    if (linking && all.indexOf(linking.anchor) >= 0) linking = null;
    render();
    return all.length;
  }
  function descendantsOf(id) {
    var out = [], direct = childrenOf(id);
    direct.forEach(function (c) { out.push(c.id); out = out.concat(descendantsOf(c.id)); });
    return out;
  }
  function toastMsg(m) { if (typeof window.toast === 'function') window.toast(m); else status(m); }

  function defaultCfg(type) {
    switch (type) {
      case 'extract': return {
        connector: 'sap_odata', service: 'API_PRODUCT_SRV', entity: 'A_Product',
        mode: 'sql', dirty_threshold: 0, retry_on_dirty: 0, rate_limit: 0, ddl_detect: false
      };
      // F2-6：数据同步一体化节点（v2 三段结构，对齐 FDL 实机四页签）
      case 'data_sync': return {
        // F2-6-J：三类来源逐项对齐实机 DB表输入 / API输入 / 数据集输入
        source: { kind: 'api', database: 'postgresql', connection: '', configMode: 'sql',
                  sql: 'select 1 as value', table: '',
                  method: 'GET', url: '', params: [], auth: 'none', headers: {}, body: '', tls: {},
                  responsePath: '', emptyResponseAll: true, flatten: true,
                  paging: false, rateLimit: false, encoding: 'UTF-8',
                  datasetType: '', dataset: '', path: '', allowRoot: 'D:/wnmp/data/etl',
                  delimiter: ',', hasHeader: true, inlineContent: '', xmlContent: '',
                  rowXPath: '*', datasetRows: [], where: '', columns: [] },
        mapping: { mode: 'same', items: [] },
        write: { connection: '', schema: 'public', table: '', tableMode: '已存在表',
                 writeMode: 'upsert', pk: [], compareField: '', logicalDelete: '',
                 preSqls: [], postSqls: [], ddlNotification: false,
                 // FDL 写入方式完整配置（doc-view-618 / 769）
                 clearMethod: 'TRUNCATE', conflictPolicy: 'update', dirtyThreshold: 0,
                 markField: '', markValues: {}, markOps: [], deleteMode: 'physical',
                 logicalDeleteColumn: 'is_deleted', tableComment: '' }
      };
      case 'raw_land': return { source_code: 'SAP_A_PRODUCT', biz_key_field: 'Product' };
      case 'transform': return { mapping_set: 'field_mappings:confirmed' };
      // 2026-11-24：FDL 数据转换节点（内部数据流：输入 → 算子 → 分发/输出）
      case 'data_transform': return {
        source: { kind: 'dataset', connection: '', configMode: 'sql', sql: 'select 1 as value', table: '',
          datasetType: 'CSV', dataset: '', path: '', allowRoot: 'D:/wnmp/data/etl',
          delimiter: ',', hasHeader: true, inlineContent: 'id,name,amount\n1,A,10\n2,B,20',
          fileType: 'csv', readMode: 'single', fileSource: 'local', fileName: '', folder: '',
          fileSuffix: 'csv,tsv,txt,xlsx,xml,json', filters: [], builtins: [], sheetMode: 'first', sheets: [],
          responsePath: '', method: 'GET', url: '', params: [], headers: {}, body: '', auth: 'none',
          tls: {}, encoding: 'UTF-8', paging: { enabled: false, mode: 'pageNum', limit: 128, step: 1, initial: 1, end: {} },
          webservice: { enabled: false, wsdlUrl: '', wsdlContent: '', operation: '', soapAction: '' } },
        inputs: [],
        operators: [
          { id: 'op1', name: '字段设置', type: 'field_settings', enabled: true,
            config: { items: [{ source: 'id', target: 'ID', type: 'int' }] } },
          { id: 'op2', name: '数据过滤', type: 'filter', enabled: true,
            config: { logic: 'AND', items: [{ field: 'ID', op: 'gte', value: '1' }] } }
        ],
        distribution: { enabled: false, branches: [] },
        outputs: [
          { id: 'out1', name: '参数输出', type: 'param', branch: '',
            config: { outputs: [{ param: 'dt_id', column: 'ID', rowScope: 'first' }] } }
        ]
      };
      case 'script': return { code: 'return rows;' };
      case 'sql_script': return { connection: '', sql: 'update public.t set c=1 where id=${id}', sql_type: 'singleSql' };
      case 'param_assignment': return {
        // F1-1c-1：v2 结构；旧任务的顶层 connection/mode 由 PipelineRunner 兜底读取
        source: { kind: 'db', database: 'postgresql', connection: '', configMode: 'sql',
                  sql: 'select 1 as value', table: '' },
        outputs: [{ field: 'value', param: 'value', type: 'string', default: '',
                    valueSource: { mode: 'column', column: 'value' }, rowScope: 'all',
                    quote: false, debugValue: '' }]
      };
      case 'condition': return { field: '', op: 'not_empty', value: '', rules: [], default_branch: '' };
      case 'invoke_task': return { target_dev: '', target_prod: '', mode: 'dev', params: [] };
      case 'loop': return {
        loopType: 'FOREACH', maxLoop: 10000,
        source: { params: [] }, conditions: { logic: 'AND', items: [] },
        continueWithError: false,
        // 旧字段保留：旧任务载入后仍可读，运行期优先 v2
        over: 'rows', max: 1000, param: '', separator: ',', body: [], counter_param: 'loop_index'
      };
      case 'notify': return { channels: [], trigger: 'error', rate_limit_sec: 60, template: '' };
      case 'dq': return { field: 'Product', rule_type: 'not_null', severity: 'error' };
      case 'clean': return { scope_table: '', inline: [] };
      case 'diff_sync': return { target: 'pg:public.', pk: [], task_code: '', source_table: '' };
      case 'load': return {
        target: 'pg:public.product_master', write_mode: 'upsert', pk: ['Product'],
        field_map: {}, compare_field: '', logical_delete: '', source_table: ''
      };
      case 'virtual':
      case 'comment': return { text: '', collapsed: false };
      default: return {};
    }
  }

  function nextPos(i) {
    var k = nodes.length + (i || 0);
    return { x: 90 + (k % 4) * 200, y: 70 + Math.floor(k / 4) * 105 };
  }

  function addNode(type, x, y, cfg, name, seq, parent) {
    var meta = typeMeta(type);
    var p = (typeof x === 'number' && typeof y === 'number') ? { x: x, y: y } : nextPos();
    var s = Number(seq) || (seqCounter++);
    if (s >= seqCounter) seqCounter = s + 1;
    var parentNode = parent ? nodeById(parent) : null;
    var container = isContainer({ type: type });
    var w = container ? CONTAINER_W : NODE_W, h = container ? CONTAINER_H : NODE_H;
    if (parentNode) {
      if (depthOf(parentNode) + 1 >= MAX_LOOP_DEPTH) { toastMsg('循环嵌套最多 ' + MAX_LOOP_DEPTH + ' 层'); return null; }
      p.x = clamp(p.x, 6, Math.max(6, parentNode.ui.w - w - 6));
      p.y = clamp(p.y, 6, Math.max(6, parentNode.ui.h - h - 6));
    } else {
      p.x = clamp(p.x, 0, CANVAS_W - w); p.y = clamp(p.y, 0, CANVAS_H - h);
    }
    var n = {
      id: uid('n'), seq: s, type: meta.type,
      name: name || meta.name, enabled: true,
      parent: parentNode ? parentNode.id : null,
      config: clone(cfg || defaultCfg(meta.type)),
      ui: { x: p.x, y: p.y, w: container ? CONTAINER_W : 0, h: container ? CONTAINER_H : 0,
            icon: meta.icon, color: meta.color }
    };
    nodes.push(n);
    selectedNode = n.id; selectedEdge = null;
    render();
    return n;
  }

  function removeNode(id) {
    var n = nodeById(id);
    if (n && isContainer(n)) {
      var cnt = descendantsOf(id).length;
      if (cnt && !window.confirm('该循环体内有 ' + cnt + ' 个子节点，删除会一并移除，确定？')) return;
      removeNodeTree(id); return;
    }
    nodes = nodes.filter(function (x) { return x.id !== id; });
    edges = edges.filter(function (e) { return e.from !== id && e.to !== id; });
    if (selectedNode === id) selectedNode = null;
    if (linkSource === id) linkSource = null;
    render();
  }

  function wouldCycle(fromId, toId, ignoreEdgeId) {
    if (fromId === toId) return true;
    var adj = {};
    edges.forEach(function (e) {
      if (e.enabled !== false && e.id !== ignoreEdgeId) { (adj[e.from] = adj[e.from] || []).push(e.to); }
    });
    var stack = [toId], seen = {};
    while (stack.length) {
      var cur = stack.pop();
      if (cur === fromId) return true;
      if (seen[cur]) continue;
      seen[cur] = 1;
      (adj[cur] || []).forEach(function (v) { stack.push(v); });
    }
    return false;
  }

  /** 连线合法性统一判据：拖拽悬停与最终落线共用，保证提示与实际结果一致 */
  function canLink(from, to, ignoreEdgeId) {
    if (!from || !to) return { ok: false, msg: '请先选择起点和终点' };
    if (from === to) return { ok: false, msg: '不能连接自身' };
    var a = nodeById(from), b = nodeById(to);
    if (!a || !b) return { ok: false, msg: '节点不存在' };
    if ((a.parent || '') !== (b.parent || '')) {
      return { ok: false, msg: '循环体是独立子流程，不能与外层直接连线；请通过循环遍历对象传递参数' };
    }
    if (edges.some(function (e) { return e.from === from && e.to === to && e.id !== ignoreEdgeId; })) {
      return { ok: false, msg: '该连线已存在' };
    }
    if (wouldCycle(from, to, ignoreEdgeId)) return { ok: false, msg: '连线会形成环，已拒绝' };
    return { ok: true, msg: '' };
  }

  function addEdge(from, to, label, enabled, opts) {
    var chk = canLink(from, to);
    if (!chk.ok) { if (!(opts && opts.quiet)) toastMsg(chk.msg); return null; }
    var e = {
      id: uid('e'), from: from, to: to, label: label || '',
      enabled: enabled !== false, condition: (opts && opts.condition) || 'ON_SUCCESS'
    };
    edges.push(e);
    render();
    return e;
  }

  /** 取画布坐标下最上层节点（嵌套子节点优先），用于拖拽落点判定 */
  function nodeAtPoint(x, y, excludeId) {
    var order = nodes.filter(function (n) { return n.id !== excludeId; }).sort(function (a, b) {
      return depthOf(b) - depthOf(a);
    });
    for (var i = 0; i < order.length; i++) {
      var n = order[i], p = absPos(n), s = nodeSize(n);
      if (x >= p.x && x <= p.x + s.w && y >= p.y && y <= p.y + s.h) return n;
    }
    return null;
  }

  function clearLinkHover() {
    Array.prototype.forEach.call(document.querySelectorAll ? document.querySelectorAll('.dag-node.link-target-ok,.dag-node.link-target-bad') : [], function (el) {
      if (el.classList) { el.classList.remove('link-target-ok'); el.classList.remove('link-target-bad'); }
    });
  }
  function setLinkHover(node, ok) {
    clearLinkHover();
    if (!node) return;
    Array.prototype.forEach.call(document.querySelectorAll ? document.querySelectorAll('.dag-node[data-id]') : [], function (el) {
      if (!el.classList || el.getAttribute('data-id') !== node.id) return;
      el.classList.add(ok ? 'link-target-ok' : 'link-target-bad');
    });
  }

  function removeEdge(id) {
    edges = edges.filter(function (e) { return e.id !== id; });
    if (selectedEdge === id) selectedEdge = null;
    render();
  }

  function nodePoint(n, out) {
    var a = absPos(n), s = nodeSize(n);
    return { x: a.x + (out ? s.w : 0), y: a.y + (isContainer(n) ? CONTAINER_HEADER / 2 : NODE_H / 2) };
  }

  function curvePath(p, q) {
    var dx = Math.max(60, Math.abs(q.x - p.x) * 0.45);
    return 'M ' + p.x + ' ' + p.y + ' C ' + (p.x + dx) + ' ' + p.y + ' ' + (q.x - dx) + ' ' + q.y + ' ' + q.x + ' ' + q.y;
  }
  function pathFor(e) {
    var a = nodeById(e.from), b = nodeById(e.to);
    if (!a || !b) return '';
    return curvePath(nodePoint(a, true), nodePoint(b, false));
  }

  function renderPalette() {
    var box = $('dagPalette');
    if (!box) return;
    var groups = ['通用', '脚本', '流程控制', '其他'];
    box.innerHTML = groups.map(function (g) {
      var items = TYPES.filter(function (t) { return (t.group || '其他') === g; });
      if (!items.length) return '';
      return '<div class="dag-palette-group"><div class="dag-palette-title">' + esc(g) + '</div>' +
        items.map(function (t) {
          return '<button type="button" draggable="true" data-type="' + t.type + '" title="' + esc(g + ' / ' + t.name + '（点击添加，或拖到画布/循环体内）') + '"><span class="ic">' + t.icon + '</span><span>' + t.name + '</span></button>';
        }).join('') + '</div>';
    }).join('');
  }

  function renderNodes() {
    var layer = $('dagNodes');
    if (!layer) return;
    // 容器先绘制（层级浅的在前），普通节点后绘制，保证子节点覆盖在容器之上
    var ordered = nodes.slice().sort(function (a, b) {
      var da = depthOf(a), db = depthOf(b);
      if (da !== db) return da - db;
      if (isContainer(a) !== isContainer(b)) return isContainer(a) ? -1 : 1;
      return Number(a.seq) - Number(b.seq);
    });
    layer.innerHTML = ordered.map(function (n) {
      var meta = typeMeta(n.type);
      var a = absPos(n), s = nodeSize(n);
      var isLinkAnchor = (linkMode && linkMode.id === n.id) || (linking && linking.anchor === n.id);
      var cls = 'dag-node' + (selectedNode === n.id ? ' sel' : '') +
        ((linkSource === n.id || isLinkAnchor) ? ' link-source' : '') +
        (n.enabled === false ? ' off' : '') + (isContainer(n) ? ' dag-container' : '') +
        (hoverContainer === n.id ? ' drop-target' : '');
      var style = 'left:' + a.x + 'px;top:' + a.y + 'px;width:' + s.w + 'px;height:' + s.h +
        'px;border-left-color:' + esc(n.ui.color || meta.color);
      if (isContainer(n)) {
        var kids = childrenOf(n.id);
        return '<div class="' + cls + '" data-id="' + n.id + '" style="' + style + '">' +
          '<div class="dag-container-head" data-container-head="1"><span class="nt">' + esc(n.seq + '. ' + n.name) + '</span>' +
          '<span class="dag-depth">L' + (depthOf(n) + 1) + ' · ' + kids.length + ' 子节点</span></div>' +
          '<div class="dag-container-hint">拖入组件或已有节点 · 支持嵌套循环（≤' + MAX_LOOP_DEPTH + ' 层）</div>' +
          (n.parent ? '<span class="nest-badge">↳ 子流程</span>' : '') +
          '<span class="dag-resize" data-resize="1" title="拖动调整循环体大小"></span>' +
          '<span class="port in" title="按住拖到上游节点连线；单击后点选上游节点"></span>' +
          '<span class="port out" title="按住拖到下游节点连线；单击后点选下游节点"></span></div>';
      }
      return '<div class="' + cls + '" data-id="' + n.id + '" style="' + style + '">' +
        '<span class="port in" title="按住拖到上游节点连线；单击后点选上游节点"></span>' +
        '<span class="nt">' + esc(n.seq + '. ' + n.name) + '</span>' +
        '<div class="nm">' + (n.type === 'data_transform'
          ? esc('⟲ ' + (((n.config.graph || {}).nodes || []).length) + ' 算子 · 双击进入画布') +
            '<span class="dt-open" data-dt-open="1" title="进入算子画布（也可双击节点）">⤢</span>'
          : esc(n.type + ' · ' + ((n.ui.icon || meta.icon) + ' ' + (n.config && n.config.connector ? n.config.connector : '')))) + '</div>' +
        (n.parent ? '<span class="nest-badge">↳ 子流程</span>' : '') +
        '<span class="port out" title="按住拖到下游节点连线；单击后点选下游节点"></span></div>';
    }).join('');
  }

  /** 连线渲染：箭头 + 16px 透明命中区 + 标签；拖拽时叠加橡皮筋预览 */
  function renderEdges() {
    var svg = $('dagEdges');
    if (!svg) return;
    var defs = '<defs>' +
      EDGE_CONDS.map(function (c) {
        return '<marker id="' + c.marker + '" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M0 0 L10 5 L0 10 z" fill="' + c.color + '"></path></marker>';
      }).join('') +
      '<marker id="dagArrowOff" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M0 0 L10 5 L0 10 z" fill="#94a3b8"></path></marker>' +
      '</defs>';
    var body = edges.map(function (e) {
      var d = pathFor(e);
      if (!d) return '';
      var cond = edgeCond(e.condition);
      var off = e.enabled === false;
      var cls = (selectedEdge === e.id ? 'sel ' : '') + cond.cls + (off ? ' off' : '');
      var marker = off ? 'dagArrowOff' : cond.marker;
      var a = nodeById(e.from), b = nodeById(e.to);
      var mid = (a && b)
        ? { x: (nodePoint(a, true).x + nodePoint(b, false).x) / 2, y: (nodePoint(a, true).y + nodePoint(b, false).y) / 2 - 9 }
        : { x: 0, y: 0 };
      var labelText = e.label || cond.label;
      var label = '<text class="edge-label ' + cond.cls + '" x="' + Math.round(mid.x) + '" y="' + Math.round(mid.y) +
        '" text-anchor="middle">' + esc(labelText) + '</text>';
      return '<g class="' + cls + '" data-id="' + e.id + '">' +
        '<path class="edge-hit" data-id="' + e.id + '" d="' + d + '"></path>' +
        '<path class="edge-line" data-id="' + e.id + '" d="' + d + '" marker-end="url(#' + marker + ')"></path>' +
        label + '</g>';
    }).join('');
    var ghost = '';
    if (linking && linking.pt && linking.anchor) {
      var anchor = nodeById(linking.anchor);
      if (anchor) {
        var p = linking.dir === 'out' ? nodePoint(anchor, true) : linking.pt;
        var q = linking.dir === 'out' ? linking.pt : nodePoint(anchor, false);
        var ok = linking.valid ? linking.valid.ok : false;
        ghost = '<path class="edge-ghost' + (ok ? '' : ' bad') + '" d="' + curvePath(p, q) + '"></path>';
      }
    }
    svg.innerHTML = defs + body + ghost;
  }

  // ── F1-3：FDL 式结构化配置面板定义 ──
  var activeTab = '';
  var OPS = ['eq', 'ne', 'is_null', 'is_not_null', 'not_empty', 'between', 'not_between',
             'in', 'not_in', 'ends_with', 'not_ends_with', 'gt', 'lt'];
  var OP_LABELS = {
    eq: '等于', ne: '不等于', is_null: '为空', is_not_null: '不为空', not_empty: '非空',
    between: '介于', not_between: '不介于', in: '属于', not_in: '不属于',
    ends_with: '结尾是', not_ends_with: '结尾不是', gt: '大于', lt: '小于'
  };
  // F2-6-J：实机「数据连接」级联三类 + 数据集类型九项（Tabbit 只读逐项取证）
  var SYNC_KINDS = [
    { value: 'db', label: 'DB表输入' }, { value: 'api', label: 'API输入' }, { value: 'dataset', label: '数据集输入' }
  ];
  var SYNC_DBS = ['PostgreSQL', 'SQLite'];
  var SYNC_DATASET_TYPES = ['Excel', 'TXT', 'XML', 'CSV', '树数据集', '存储过程', '程序数据集', '内置数据集', '关联数据集'];
  var TAB_DEFS = {
    extract: [
      { tab: '数据来源', fields: [
        ['connector', '数据连接 / 驱动', 'text'], ['mode', '配置方式', 'select', ['sql', 'table', 'proc', 'odata']],
        ['service', '服务（OData）', 'text'], ['entity', '实体 / 表', 'text'],
        ['sql', 'SQL（支持 ${参数}）', 'textarea'], ['time_column', '增量时间列', 'text']
      ] },
      { tab: '同步策略', fields: [
        ['dirty_threshold', '脏数据阈值', 'number'], ['retry_on_dirty', '脏数据自动重试次数', 'number'],
        ['rate_limit', '限流（行/秒，0=不限）', 'number'], ['state_key', '断点状态键', 'text']
      ] },
      { tab: 'OData/REST 请求', fields: [
        ['url', 'REST 端点（host 须在出域白名单）', 'text'],
        ['method', '请求方法', 'select', ['GET', 'POST']],
        ['version', 'OData 版本', 'select', ['v2', 'v4']],
        ['auth_profile', 'SAP OData 凭据模式', 'select', ['AUTH', 'POST']],
        ['auth_type', 'REST 认证方式', 'select', ['none', 'basic', 'hmac']],
        ['auth_user_key', 'Basic 账号 secrets.ini 键名', 'text'],
        ['auth_pass_key', 'Basic 口令 secrets.ini 键名', 'text'],
        ['headers', '请求头 JSON（禁止填明文凭据）', 'json'],
        ['query', '查询参数 JSON', 'json'],
        ['page_param', '分页参数名', 'text'], ['max_pages', '最大页数', 'number'],
        ['page_size', '每页条数', 'number'], ['data_path', '响应数据路径', 'text'],
        ['since_field', '增量时间列', 'text'], ['limit', '单次上限', 'number']
      ] }
    ],
    // F2-6：数据同步一体化——来源/去向与映射/写入方式三页签（对齐 FDL 实机原文）
    data_sync: [
      // F2-6-J：三类来源按实机差异联动渲染，不再把所有字段平铺
      { tab: '数据来源', special: 'syncSource' },
      { tab: '数据去向与映射', special: 'syncMapping' },
      { tab: '写入方式', special: 'syncWrite' }
    ],
    // 2026-11-24：FDL 数据转换节点四页签（实机：数据输入 → 算子画布 → 分发 → 输出）
    data_transform: [
      { tab: '数据输入', special: 'transformSource' },
      { tab: '转换算子', special: 'transformOperators' },
      { tab: '数据分发', special: 'transformDistribution' },
      { tab: '数据输出', special: 'transformOutputs' }
    ],
    raw_land: [
      { tab: '原始层配置', fields: [
        ['source_code', '来源编码', 'text'], ['biz_key_field', '业务主键字段', 'text'],
        ['checkpoint_field', '断点字段', 'text'], ['endpoint', '接口端点', 'text']
      ] }
    ],
    transform: [
      { tab: '转换配置', fields: [
        ['mapping_set', '字段映射集', 'text'], ['map', '映射（JSON）', 'textarea']
      ] },
      { tab: '输出校验', fields: [
        ['require_nonempty', '输出不得为空', 'bool'], ['expect_columns', '期望列（逗号分隔）', 'text']
      ] }
    ],
    script: [
      { tab: '内存脚本', fields: [
        ['code', '脚本表达式（支持 ${参数}）', 'textarea']
      ] }
    ],
    sql_script: [
      { tab: 'SQL脚本', special: 'sqlScript' }
    ],
    param_assignment: [
      { tab: '数据来源', fields: [
        ['source.kind', '数据源类型', 'select', ['db', 'api', 'dataset']],
        ['source.database', '数据库类型', 'select', ['postgresql', 'sqlite']],
        ['source.connection', '数据连接', 'text'],
        ['source.configMode', '配置方式', 'select', ['sql', 'table']],
        ['source.sql', 'SQL（支持 ${参数}）', 'textarea'],
        ['source.table', '选表（table 模式）', 'text']
      ] },
      { tab: '输出参数', special: 'outputs' }
    ],
    condition: [
      { tab: '条件配置', special: 'condition' },
      { tab: '参数路由', fields: [
        ['conditionItems', '参数条件（JSON 数组：conditionString/branch）', 'textarea']
      ] }
    ],
    invoke_task: [
      { tab: '调用配置', fields: [
        ['target_dev', '开发模式目标任务', 'text'], ['target_prod', '生产模式目标任务', 'text'],
        ['mode', '运行模式', 'select', ['dev', 'prod']]
      ] },
      { tab: '参数传递', fields: [
        ['params', '传递参数（JSON 数组）', 'textarea']
      ] }
    ],
    loop: [
      { tab: '循环配置', fields: [
        ['maxLoop', '循环限制（最多循环次数）', 'number'],
        ['loopType', '循环方式', 'select', {
          FOREACH: '遍历循环 (foreach)', DO_WHILE: '条件循环 (do-while)', ROWS: '按行循环（旧版）'
        }],
        ['continueWithError', '节点报错时，继续执行循环', 'bool'],
        ['counter_param', '循环次数变量名（loopTimes）', 'text']
      ] },
      { tab: '循环体', special: 'loopBody' }
    ],
    notify: [
      { tab: '通知配置', special: 'notify' }
    ],
    dq: [
      { tab: '质量断言', fields: [
        ['field', '字段', 'text'], ['rule_type', '规则类型', 'text'],
        ['severity', '级别', 'select', ['error', 'warn']], ['threshold', '阈值', 'text']
      ] }
    ],
    clean: [
      { tab: '清洗规则', fields: [
        ['scope_table', '作用表', 'text'], ['inline', '规则（JSON 数组）', 'textarea']
      ] }
    ],
    diff_sync: [
      { tab: '比对配置', fields: [
        ['target', '目标（pg:public.xxx）', 'text'], ['pk', '逻辑主键（JSON 数组）', 'textarea'],
        ['source_table', '来源表', 'text'], ['task_code', '关联任务', 'text']
      ] }
    ],
    load: [
      { tab: '数据去向', fields: [
        ['target', '目标表（pg:public.xxx）', 'text'], ['field_map', '字段映射（JSON）', 'textarea']
      ] },
      { tab: '写入策略', fields: [
        ['write_mode', '写入方式', 'select', ['upsert', 'append', 'delete', 'diff']],
        ['pk', '逻辑主键（JSON 数组）', 'textarea'], ['compare_field', '比对字段', 'text'],
        ['logical_delete', '逻辑删除标记', 'text'], ['source_table', '来源表', 'text'],
        ['where', '删除条件（delete 模式必填）', 'text']
      ] },
      { tab: 'FDL兼容', fields: [
        ['to_schema', '目标 schema', 'text'], ['to_table', '目标表', 'text'],
        ['fieldTransferItems', '字段映射项（JSON 数组）', 'textarea'],
        ['logicalPrimaryKey', '复合主键（JSON 数组）', 'textarea'],
        ['preSqls', '前置 SQL（JSON 数组或文本）', 'textarea'],
        ['postSqls', '后置 SQL（JSON 数组或文本）', 'textarea'],
        ['ddlNotification', '开启 DDL 通知', 'bool']
      ] }
    ],
    virtual: [{ tab: '备注', fields: [['text', '备注内容', 'textarea'], ['collapsed', '默认折叠', 'bool']] }],
    comment: [{ tab: '备注', fields: [['text', '备注内容', 'textarea'], ['collapsed', '默认折叠', 'bool']] }]
  };

  function tabsFor(type) {
    return [{ tab: '节点信息' }].concat(TAB_DEFS[type] || []).concat([{ tab: '高级' }]);
  }

  function fieldHtml(n, def) {
    var k = def[0], label = def[1], kind = def[2] || 'text', opts = def[3];
    var v = getCfg(n.config, k);
    var wide = (kind === 'textarea' || kind === 'json') ? ' class="wide"' : '';
    if (kind === 'bool') {
      return '<label class="row"><input type="checkbox" data-cfg="' + esc(k) + '" ' + (v ? 'checked' : '') + '> <b>' + esc(label) + '</b></label>';
    }
    var h = '<label' + wide + '><b>' + esc(label) + '</b>';
    if (kind === 'select') {
      var list = Array.isArray(opts) ? opts : Object.keys(opts || {});
      h += '<select data-cfg="' + esc(k) + '">' + list.map(function (o) {
        var txt = Array.isArray(opts) ? o : opts[o];
        return '<option value="' + esc(o) + '"' + (String(v) === String(o) ? ' selected' : '') + '>' + esc(txt) + '</option>';
      }).join('') + '</select>';
    } else if (kind === 'textarea' || kind === 'json') {
      var tv = (typeof v === 'string') ? v : JSON.stringify(v == null ? {} : v);
      h += '<textarea data-cfg="' + esc(k) + '"' + (kind === 'json' ? ' data-json="1"' : '') + '>' + esc(tv) + '</textarea>';
    } else {
      h += '<input type="' + (kind === 'number' ? 'number' : 'text') + '" data-cfg="' + esc(k) + '" value="' + esc(v == null ? '' : String(v)) + '">';
    }
    return h + '</label>';
  }

  function outputsHtml(n) {
    var outs = Array.isArray(n.config.outputs) ? n.config.outputs : [];
    var rows = outs.map(function (o, i) {
      var vs = o.valueSource || {};
      var scope = o.rowScope || (o.field ? 'first' : 'all'); // 旧配置默认首行
      return '<tr>' +
        '<td><input data-out="param" data-idx="' + i + '" value="' + esc(o.param || '') + '" placeholder="参数名"></td>' +
        '<td><input data-out="field" data-idx="' + i + '" value="' + esc(vs.column || o.field || '') + '" placeholder="列名"></td>' +
        '<td><select data-out="rowScope" data-idx="' + i + '">' +
          '<option value="all"' + (scope === 'all' ? ' selected' : '') + '>所有行</option>' +
          '<option value="first"' + (scope === 'first' ? ' selected' : '') + '>首行</option></select></td>' +
        '<td><label class="chk"><input type="checkbox" data-out="quote" data-idx="' + i + '"' + (o.quote ? ' checked' : '') + '> 闭包符</label></td>' +
        '<td><select data-out="type" data-idx="' + i + '">' + ['string', 'number', 'bool'].map(function (t) {
          return '<option' + ((o.type || 'string') === t ? ' selected' : '') + '>' + t + '</option>';
        }).join('') + '</select></td>' +
        '<td><input data-out="debugValue" data-idx="' + i + '" value="' + esc(o.debugValue == null ? '' : o.debugValue) + '" placeholder="预览自动填前5值"></td>' +
        '<td><input data-out="default" data-idx="' + i + '" value="' + esc(o.default == null ? '' : o.default) + '" placeholder="开发期默认值"></td>' +
        '<td><button type="button" class="btn sm danger" data-act="out-del" data-idx="' + i + '">删</button></td></tr>';
    }).join('');
    return '<div class="dag-fields"><div class="wide"><table class="dag-out-table"><thead><tr>' +
      '<th>参数名</th><th>值来源（列）</th><th>行范围</th><th>闭包符</th><th>类型</th><th>调试值</th><th>开发期默认值</th><th></th></tr></thead><tbody>' + rows + '</tbody></table></div>' +
      '<div class="row wide"><button type="button" class="btn sm" data-act="out-add">+ 添加输出参数</button>' +
      '<span class="hint">用 ${参数名} 在下游引用；闭包符为每个值加引号（不可再叠加 \'${参数名}\' 写法）；调试值由参数预览自动填前5值，仅开发期生效；默认值仅开发期兜底，正式运行不参与。</span></div></div>';
  }

  /**
   * F2-6-J：数据同步「数据来源」——三来源联动（Tabbit 实机逐项取证 2026-11-23）
   * DB表输入：级联二级 PostgreSQL/SQLite + 数据连接 + 测试连接 + 数据预览；
   *           实机无 SQL/选表配置（那是参数赋值节点页签），本地取数范围以「本地扩展」显式标注。
   * API输入：叶子 + API配置(GET/POST、导入配置、Params/Authorization/Headers/TLS/SSL) +
   *          返回值处理(响应体处理/为空返回全部/展开二维表) + 高级配置(分页/频率/编码)。
   * 数据集输入：二级 服务器数据集 + 数据预览 + 数据集类型(9 项) + 数据集 + 原文说明。
   */
  function syncSourceHtml(n) {
    var cfg = n.config || {};
    var s = (cfg.source && typeof cfg.source === 'object') ? cfg.source : {};
    var kind = String(s.kind || 'db');
    var kindLabel = 'DB表输入';
    SYNC_KINDS.forEach(function (k) { if (k.value === kind) { kindLabel = k.label; } });
    var h = '<div class="dag-fields">';
    h += '<div class="wide"><b>数据连接（级联）</b><div class="row">' +
      '<select data-cfg="source.kind">' + SYNC_KINDS.map(function (k) {
        return '<option value="' + k.value + '"' + (kind === k.value ? ' selected' : '') + '>' + k.label + '</option>';
      }).join('') + '</select>';
    if (kind === 'db') {
      var db = String(s.database || 'PostgreSQL');
      h += '<select data-cfg="source.database">' + SYNC_DBS.map(function (d) {
        return '<option' + (db === d ? ' selected' : '') + '>' + d + '</option>';
      }).join('') + '</select>';
    } else if (kind === 'dataset') {
      h += '<input value="服务器数据集" disabled>';
    }
    h += '</div><span class="hint">实机顶层三类：DB表输入（二级 PostgreSQL / SQLite）、API输入（叶子）、数据集输入（二级 服务器数据集）。当前：' +
      esc(kindLabel) + '。切换来源后本页配置按实机差异重绘，旧配置不丢失。</span></div>';

    if (kind === 'db') {
      h += fieldHtml(n, ['source.connection', '数据连接（如 ERPDATA）', 'text']);
      h += '<div class="row wide"><button type="button" class="btn sm" data-act="sync-source-test">测试连接</button>' +
        '<span class="hint" id="dagSyncSourceTestHint">走本地 /api/fdl/source/test，不修改配置。</span></div>';
      h += '<div class="wide"><b>取数范围（本地扩展，实机「数据同步」DB 分支无此项）</b>' +
        '<span class="hint">实机该分支只有连接 / 测试连接 / 数据预览；本地取数必须指定 SQL 或表，故保留此项并显式标注，不冒充实机原文。</span></div>';
      h += fieldHtml(n, ['source.configMode', '配置方式', 'select', ['sql', 'table']]);
      h += fieldHtml(n, ['source.sql', 'SQL（支持 ${参数}）', 'textarea']);
      h += fieldHtml(n, ['source.table', '选表（table 模式）', 'text']);
      h += '<div class="wide"><b>数据过滤（FDL 选表配置项）</b>' +
        '<span class="hint">使用所选数据库语法写 WHERE 条件，不写 WHERE 关键字；支持 ${参数}，不支持 limit。</span></div>';
      h += fieldHtml(n, ['source.where', '数据过滤条件（如 status = ${status}）', 'text']);
      h += fieldHtml(n, ['source.columns', '字段筛选（JSON 数组，如 ["id","name"]；空=全部字段）', 'json']);
    } else if (kind === 'api') {
      h += '<div class="wide"><b>API配置</b></div>';
      h += fieldHtml(n, ['source.method', '请求方法', 'select', ['GET', 'POST', 'PUT', 'DELETE']]);
      h += '<div class="row wide"><button type="button" class="btn sm" disabled>导入配置（本地未实现）</button>' +
        '<span class="hint">实机有此按钮；本地不做假导入。</span></div>';
      var params = Array.isArray(s.params) ? s.params : [];
      var prows = params.map(function (p, i) {
        return '<tr><td><input data-sync-param="name" data-idx="' + i + '" value="' + esc(p.name || '') + '" placeholder="参数名"></td>' +
          '<td><input data-sync-param="value" data-idx="' + i + '" value="' + esc(p.value == null ? '' : p.value) + '" placeholder="参数值，支持 ${参数}"></td>' +
          '<td><button type="button" class="btn sm danger" data-act="sync-param-del" data-idx="' + i + '">删</button></td></tr>';
      }).join('');
      h += '<div class="wide"><b>Params（Query 参数）</b><table class="dag-out-table"><thead><tr><th>参数名</th><th>参数值</th><th></th></tr></thead><tbody>' +
        prows + '</tbody></table><button type="button" class="btn sm" data-act="sync-param-add">+ 添加Query参数</button></div>';
      h += '<div class="wide"><b>Authorization</b>' +
        fieldHtml(n, ['source.auth', '认证方式（凭据用 env / secrets.ini，禁止明文）', 'select', ['none', 'basic', 'hmac']]) + '</div>';
      h += '<div class="wide"><b>Headers</b>' +
        fieldHtml(n, ['source.headers', '请求头（JSON 对象，值支持 ${参数}，如 {"X-Token":"${token}"}）', 'json']) + '</div>';
      h += '<div class="wide"><b>Body（请求体）</b>' +
        fieldHtml(n, ['source.body', '请求体文本，支持 ${参数}；JSON 形态自动补 Content-Type', 'textarea']) + '</div>';
      h += '<div class="wide"><b>TLS/SSL</b>' +
        fieldHtml(n, ['source.tls', 'TLS 配置（JSON，如 {"verify":true}；verify=false 仅限自签内网，默认严格校验）', 'json']) + '</div>';
      h += '<div class="wide"><b>返回值处理</b></div>';
      h += fieldHtml(n, ['source.responsePath', '响应体处理（JSONPath，为空返回全部）', 'text']);
      h += fieldHtml(n, ['source.emptyResponseAll', '为空返回全部', 'bool']);
      h += fieldHtml(n, ['source.flatten', '将解析后的JSON数据展开为二维表', 'bool']);
      h += '<div class="wide"><span class="hint">实机此处有「帮助文档」链接与更多 JSON 路径写法；本地不编造外部链接地址。本地仅支持点分路径子集。</span></div>';
      h += '<div class="wide"><b>高级配置</b></div>';
      h += fieldHtml(n, ['source.paging', '分页取数', 'bool']);
      h += fieldHtml(n, ['source.rateLimit', '调用频率控制', 'bool']);
      h += fieldHtml(n, ['source.encoding', '响应字符编码', 'select', ['UTF-8', 'GBK', 'GB18030']]);
      h += fieldHtml(n, ['source.url', '请求URL，支持引用参数', 'text']);
    } else {
      h += fieldHtml(n, ['source.datasetType', '数据集类型', 'select', [''].concat(SYNC_DATASET_TYPES)]);
      h += fieldHtml(n, ['source.dataset', '数据集', 'text']);
      h += '<div class="wide"><span class="hint">说明：支持读取文件数据集（Excel、TXT、XML、CSV）、树数据集、存储过程、程序数据集、内置数据集、关联数据集。' +
        '其中存储过程、程序数据集、内置数据集、关联数据集仅在FineReport设计器可定义。</span></div>';
      var dt = String(s.datasetType || '');
      if (dt === 'CSV' || dt === 'TXT') {
        h += '<div class="wide"><b>本地文件取数（CSV / TXT 真实解析）</b></div>';
        h += fieldHtml(n, ['source.path', '文件路径（须在允许根目录内）', 'text']);
        h += fieldHtml(n, ['source.allowRoot', '允许根目录', 'text']);
        h += fieldHtml(n, ['source.delimiter', '分隔符（CSV 默认逗号，TXT 可填 \\t）', 'text']);
        h += fieldHtml(n, ['source.encoding', '源编码', 'select', ['UTF-8', 'GBK']]);
        h += fieldHtml(n, ['source.hasHeader', '首行为表头', 'bool']);
        h += fieldHtml(n, ['source.inlineContent', '内嵌文本（预览用，优先级高于文件）', 'textarea']);
      } else if (dt === 'XML') {
        h += '<div class="wide"><b>本地 XML 取数（SimpleXML，禁用外部实体）</b></div>';
        h += fieldHtml(n, ['source.path', 'XML 文件路径', 'text']);
        h += fieldHtml(n, ['source.xmlContent', '内嵌 XML（预览用，优先级高于文件）', 'textarea']);
        h += fieldHtml(n, ['source.rowXPath', '行节点路径（点分；* = 根节点下所有节点）', 'text']);
      } else if (dt === '内置数据集') {
        h += '<div class="wide"><b>本地内置数据集（任务内嵌行，等价物）</b>' +
          '<span class="hint">实机内置数据集在 FineReport 设计器定义；本地以任务内嵌 rows 实现同类能力，不冒充设计器对象。</span></div>';
        h += fieldHtml(n, ['source.datasetRows', '数据行（JSON 数组）', 'json']);
      } else if (dt) {
        h += '<div class="wide"><span class="hint">本地尚未实现「' + esc(dt) +
          '」取数：Excel 需 PhpSpreadsheet（当前环境未安装），树/存储过程/程序/关联数据集属 FineReport 设计器定义，本地无对应实体。运行与预览会明确报错，不返回伪造数据。</span></div>';
      }
    }
    h += '<div class="row wide"><button type="button" class="btn sm" data-act="sync-preview">数据预览</button>' +
      '<label>模拟第 <select id="dagSyncSourceLoopIndex">' +
      [1, 2, 3, 4, 5].map(function (k) { return '<option value="' + k + '">' + k + '</option>'; }).join('') +
      '</select> 次循环</label>' +
      '<span class="hint" id="dagSyncPreviewHint">只读预览来源取数（不写库、不运行、不保存）。循环容器内按「模拟第 N 次循环」注入参数调试值。</span></div>' +
      '<div class="wide" id="dagSyncPreviewBox"></div></div>';
    return h;
  }

  /** F2-6：数据同步「数据去向与映射」——目标连接/库表 + 字段映射表（对齐 FDL 实机列头） */
  function syncMappingHtml(n) {
    var cfg = n.config || {};
    var w = (cfg.write && typeof cfg.write === 'object') ? cfg.write : {};
    var m = (cfg.mapping && typeof cfg.mapping === 'object') ? cfg.mapping : {};
    var items = Array.isArray(m.items) ? m.items : [];
    var rows = items.map(function (it, i) {
      return '<tr>' +
        '<td><input data-map="source" data-idx="' + i + '" value="' + esc(it.source || '') + '" placeholder="来源字段"></td>' +
        '<td><input data-map="sourceType" data-idx="' + i + '" value="' + esc(it.sourceType || '') + '" placeholder="类型"></td>' +
        '<td><input data-map="target" data-idx="' + i + '" value="' + esc(it.target || '') + '" placeholder="目标字段"></td>' +
        '<td><input data-map="targetType" data-idx="' + i + '" value="' + esc(it.targetType || '') + '" placeholder="类型"></td>' +
        '<td><input data-map="comment" data-idx="' + i + '" value="' + esc(it.comment || '') + '" placeholder="注释"></td>' +
        '<td><input type="checkbox" data-map="pk" data-idx="' + i + '"' + (it.pk ? ' checked' : '') + '></td>' +
        '<td><input type="checkbox" data-map="notNull" data-idx="' + i + '"' + (it.notNull ? ' checked' : '') + '></td>' +
        '<td><input type="checkbox" data-map="partition" data-idx="' + i + '"' + (it.partition ? ' checked' : '') + '></td>' +
        '<td><button type="button" class="btn sm danger" data-act="map-del" data-idx="' + i + '">删</button></td></tr>';
    }).join('');
    return '<div class="dag-fields">' +
      '<div class="row"><label><b>目标数据连接</b><input data-cfg="write.connection" value="' + esc(w.connection || '') + '" placeholder="PostgreSQL / ..."></label>' +
      '<label><b>模式</b><input data-cfg="write.schema" value="' + esc(w.schema || 'public') + '"></label>' +
      '<label><b>目标表</b><input data-cfg="write.table" value="' + esc(w.table || '') + '"></label></div>' +
      '<div class="wide"><b>字段映射</b>' +
      '<select data-cfg="mapping.mode"><option value="same"' + ((m.mode || 'same') === 'same' ? ' selected' : '') + '>同名映射</option>' +
      '<option value="custom"' + (m.mode === 'custom' ? ' selected' : '') + '>自定义映射</option>' +
      '<option value="pos"' + (m.mode === 'pos' ? ' selected' : '') + '>同行映射（按顺序一一对应）</option></select>' +
      '<span class="hint">映射表列头对齐实机：来源表字段 / 类型 / 目标表字段 / 类型 / 注释 / 主键 / Not Null / 分区键。字段类型/注释/PK/NotNull 在「新建表」时参与真实 CREATE TABLE；分区键暂无落地（不会伪造）。</span></div>' +
      '<div class="wide"><table class="dag-out-table"><thead><tr>' +
      '<th>来源表字段</th><th>类型</th><th>目标表字段</th><th>类型</th><th>注释</th><th>主键</th><th>Not Null</th><th>分区键</th><th></th>' +
      '</tr></thead><tbody>' + rows + '</tbody></table></div>' +
      '<div class="row wide"><button type="button" class="btn sm" data-act="map-add">+ 添加映射</button>' +
      '<button type="button" class="btn sm" data-act="sync-refetch">重新获取字段</button>' +
      '<span class="hint">「重新获取」复用只读预览端点取来源列头并回填映射，不写库。</span></div>' +
      '<div class="row wide"><label>模拟第 <select id="dagSyncLoopIndex">' +
      [1, 2, 3, 4, 5].map(function (k) { return '<option value="' + k + '">' + k + '</option>'; }).join('') +
      '</select> 次循环</label>' +
      '<button type="button" class="btn sm" data-act="sync-preview">数据预览</button>' +
      '<span class="hint" id="dagSyncPreviewHint">只读预览来源取数（循环容器内按「模拟第 N 次循环」注入参数调试值），不会运行或保存任务。</span></div>' +
      '<div class="wide" id="dagSyncPreviewBox"></div></div>';
  }

  /** 2026-11-24：写入方式完整面板（FDL doc-view-618 / 769 三种写入方式） */
  function syncWriteHtml(n) {
    var cfg = n.config || {};
    var w = (cfg.write && typeof cfg.write === 'object') ? cfg.write : {};
    var ops = Array.isArray(w.markOps) ? w.markOps : [];
    var modes = [
      ['upsert', '追加/更新（旧配置兼容：ON CONFLICT 更新）'],
      ['append', '追加写入数据（无主键直接新增）'],
      ['clear_rewrite', '清空目标表，再写入数据'],
      ['mark_delete', '基于标识字段，新增/修改/删除数据'],
      ['delete', '条件删除（旧配置兼容，必须带 where）']
    ];
    var h = '<div class="dag-fields">';
    h += '<div class="wide"><b>目标表</b><span class="hint">FDL：自动建表或已存在表；目标表名支持 ${参数}（字段映射为配置时静态快照，运行中不动态重构）。</span></div>';
    h += fieldHtml(n, ['write.tableMode', '目标表类型（新建表=自动建表）', 'select', ['已存在表', '新建表']]);
    h += fieldHtml(n, ['write.tableComment', '表注释（PostgreSQL 落地，最大 500 字符）', 'text']);
    h += '<div class="wide"><b>写入方式（FDL 三种 + 旧配置兼容）</b>' +
      '<select data-cfg="write.writeMode">' + modes.map(function (m) {
        return '<option value="' + m[0] + '"' + ((w.writeMode || 'upsert') === m[0] ? ' selected' : '') + '>' + m[1] + '</option>';
      }).join('') + '</select></div>';
    h += '<div class="wide"><b>主键映射与主键冲突策略</b>' +
      '<span class="hint">主键不同追加；主键相同按策略处理。主键含 NULL 时不触发冲突（与 FDL 一致）。</span></div>';
    h += fieldHtml(n, ['write.pk', '逻辑主键（JSON 数组，如 ["id"]）', 'json']);
    h += fieldHtml(n, ['write.conflictPolicy', '主键冲突策略：update=更新数据 / ignore=忽略冲突 / dirty=记为脏数据 / error=运行报错',
      'select', ['update', 'ignore', 'dirty', 'error']]);
    h += fieldHtml(n, ['write.dirtyThreshold', '脏数据阈值（0=不设阈值；达到即中止并回滚）', 'number']);
    h += '<div class="wide" data-write-for="clear_rewrite"><b>清空目标表，再写入数据</b>' +
      '<span class="hint">TRUNCATE+WRITE 快但可能锁表；DELETE+WRITE 逐行删、支持事务。INSERT OVERWRITE 仅特定目标库支持，本地不假实现。</span></div>';
    h += fieldHtml(n, ['write.clearMethod', '清表执行方式', 'select', ['TRUNCATE', 'DELETE']]);
    h += '<div class="wide" data-write-for="mark_delete"><b>基于标识字段新增/修改/删除</b>' +
      '<span class="hint">勾选操作 + 标识字段/标识值；不填标识值时仅允许单一操作。更新或删除时主键映射必填。</span></div>';
    h += '<div class="wide" data-write-for="mark_delete">' +
      ['insert', 'update', 'delete'].map(function (op) {
        var label = { insert: '新增', update: '修改', delete: '删除' }[op];
        return '<label style="margin-right:12px"><input type="checkbox" data-mark-op="' + op + '"' +
          (ops.indexOf(op) >= 0 ? ' checked' : '') + '> ' + label + '</label>';
      }).join('') + '</div>';
    h += fieldHtml(n, ['write.markField', '标识字段（如 状态）', 'text']);
    h += fieldHtml(n, ['write.markValues', '标识值→操作（JSON，如 {"热销":"insert","一般":"delete","火爆":"update"}）', 'json']);
    h += fieldHtml(n, ['write.deleteMode', '删除方式（physical=物理删除 / logical=逻辑删除）', 'select', ['physical', 'logical']]);
    h += fieldHtml(n, ['write.logicalDeleteColumn', '逻辑删除标记列（逻辑删除时使用）', 'text']);
    h += '<div class="wide"><b>事务控制</b>' +
      '<span class="hint">本地写入始终单事务：前置 SQL → 核心写入 → 后置 SQL，失败整体回滚。支持 @target_tbl_nm_full / @target_schema_nm / @target_tbl_nm；本地无中间表模型，@temp_* 按官方语义置空。</span></div>';
    h += fieldHtml(n, ['write.preSqls', '前置 SQL（JSON 数组，支持 ${参数} 与 @target_*）', 'json']);
    h += fieldHtml(n, ['write.postSqls', '后置 SQL（JSON 数组，支持 ${参数} 与 @target_*）', 'json']);
    h += fieldHtml(n, ['write.ddlNotification', '开启 DDL 通知', 'bool']);
    return h + '</div>';
  }

  function syncWriteToggle() {
    var box = $('dagProps');
    if (!box) { return; }
    var n = selectedNode ? nodeById(selectedNode) : null;
    var mode = (n && n.config && n.config.write && n.config.write.writeMode) || 'upsert';
    Array.prototype.forEach.call(box.querySelectorAll('[data-write-for]'), function (el) {
      var list = (el.getAttribute('data-write-for') || '').split(',');
      el.style.display = list.indexOf(mode) >= 0 ? '' : 'none';
    });
  }

  /** F2-5：收集任务内所有参数赋值节点的输出参数，供循环容器「遍历对象」勾选 */
  function assignedParams() {
    var out = [];
    nodes.forEach(function (n) {
      if (!n || n.type !== 'param_assignment' || !n.config) return;
      (n.config.outputs || []).forEach(function (o) {
        if (!o || !o.param) return;
        out.push({ name: String(o.param), node: n.name || n.type });
      });
    });
    return out;
  }

  function condSummary(cfg) {
    var c = (cfg && cfg.conditions && typeof cfg.conditions === 'object') ? cfg.conditions : {};
    var items = Array.isArray(c.items) ? c.items : [];
    if (!items.length) return '未配置条件（至少执行一次后判定）';
    return (c.logic === 'OR' ? '或' : '且') + ' · ' + items.length + ' 条条件';
  }

  /** 2026-11-24：循环体子流程面板——画布拖拽维护，此处只展示层级与顺序 */
  function loopBodyHtml(n) {
    var kids = childrenOf(n.id);
    var rows = kids.map(function (c) {
      var meta = typeMeta(c.type);
      return '<tr><td>' + esc(c.seq) + '</td><td>' + esc(meta.name) + ' / ' + esc(c.type) + '</td>' +
        '<td>' + esc(c.name) + '</td><td>' + (isContainer(c) ? childrenOf(c.id).length + ' 个' : '—') + '</td>' +
        '<td><button type="button" class="btn sm" data-act="loop-body-select" data-id="' + esc(c.id) + '">定位</button> ' +
        '<button type="button" class="btn sm" data-act="loop-body-out" data-id="' + esc(c.id) + '">移出</button> ' +
        '<button type="button" class="btn sm danger" data-act="loop-body-del" data-id="' + esc(c.id) + '">删除</button></td></tr>';
    }).join('');
    return '<div class="dag-fields"><div class="wide dag-hint">' +
      '循环体是独立子流程：从左侧组件面板拖入节点到画布上的容器框内，或把已有节点拖入；容器可继续嵌套循环（最多 ' +
      MAX_LOOP_DEPTH + ' 层）。保存时子节点自动写入 <code>config.body</code>，运行期由循环容器逐轮按序执行。' +
      '<br>跨容器连线被禁止：内外层通过「遍历对象 / 参数」传递数据。</div>' +
      '<div class="wide"><table class="dag-out-table"><thead><tr><th>序号</th><th>类型</th><th>名称</th><th>子节点</th><th>操作</th></tr></thead><tbody>' +
      (rows || '<tr><td colspan="5">（循环体为空，请拖动组件到画布上的容器框内）</td></tr>') +
      '</tbody></table></div>' +
      '<div class="row wide"><button type="button" class="btn sm" data-act="loop-body-fit">自动整理循环体布局</button>' +
      '<span class="hint">当前深度 L' + (depthOf(n) + 1) + ' / ' + MAX_LOOP_DEPTH + '</span></div></div>';
  }

  /** F2-5：循环配置扩展区——遍历对象勾选树 + 执行条件（对齐 FDL 实机文案） */
  function loopSourceHtml(n) {
    var cfg = n.config || {};
    var mode = String(getCfg(cfg, 'loopType') || 'FOREACH');
    var src = (cfg.source && typeof cfg.source === 'object') ? cfg.source : {};
    var picked = Array.isArray(src.params) ? src.params.slice() : [];
    var oldParam = String(cfg.param || '');
    if (oldParam && !picked.some(function (p) { return p && p.name === oldParam; })) {
      picked.push({ name: oldParam, node: '' });
    }
    var available = assignedParams();
    picked.forEach(function (p) {
      if (!p || !p.name) return;
      if (!available.some(function (a) { return a.name === p.name; })) {
        available.push({ name: p.name, node: p.node || '（旧配置）' });
      }
    });
    var checked = function (name) {
      return picked.some(function (p) { return p && p.name === name; });
    };
    var rows = available.map(function (a) {
      return '<label class="row" style="margin-left:12px"><input type="checkbox" data-loop-param="' + esc(a.name) +
        '" data-loop-node="' + esc(a.node) + '"' + (checked(a.name) ? ' checked' : '') + '> <b>' + esc(a.name) +
        '</b><span class="hint" style="margin-left:6px">' + esc(a.node) + '</span></label>';
    }).join('');
    var cond = mode === 'DO_WHILE'
      ? '<div class="row wide"><button type="button" class="btn sm" data-act="loop-condition">配置条件</button>' +
        '<span class="hint">' + esc(condSummary(cfg)) + '</span></div>'
      : '<div class="row wide"><span class="hint">所选参数输出的结果遍历完时结束循环</span></div>';
    return '<div class="dag-fields">' +
      '<div class="wide"><b>' + (mode === 'DO_WHILE' ? '遍历对象（可选）' : '遍历对象') + '</b>' +
      '<label class="row"><input type="checkbox" disabled> <b>任务赋值参数</b></label>' +
      (rows || '<div class="hint" style="margin-left:12px">暂无赋值参数（请先在参数赋值节点添加输出参数）</div>') +
      '<label class="row"><input type="checkbox" disabled> <b>全局赋值参数</b></label>' +
      '<div class="hint" style="margin-left:12px">暂无全局赋值参数</div>' +
      '<span class="hint">提示：若存在同名参数，则限制只有一个参数可以被选中。</span></div>' +
      '<div class="wide"><b>执行条件</b>' + cond + '</div></div>';
  }

  function conditionHtml(n) {
    var rules = Array.isArray(n.config.rules) ? n.config.rules : [];
    var branches = edges.filter(function (e) { return e.from === n.id; })
      .map(function (e) { return e.label || '(未命名)'; });
    var rows = rules.map(function (r, i) {
      return '<tr><td><input data-rule="field" data-idx="' + i + '" value="' + esc(r.field || '') + '"></td>' +
        '<td><select data-rule="op" data-idx="' + i + '">' + OPS.map(function (op) {
          return '<option value="' + op + '"' + ((r.op || 'eq') === op ? ' selected' : '') + '>' + OP_LABELS[op] + '</option>';
        }).join('') + '</select></td>' +
        '<td><input data-rule="value" data-idx="' + i + '" value="' + esc(r.value || '') + '"></td>' +
        '<td><input data-rule="branch" data-idx="' + i + '" value="' + esc(r.branch || '') + '" placeholder="出边标签"></td>' +
        '<td><button type="button" class="btn sm danger" data-act="rule-del" data-idx="' + i + '">删</button></td></tr>';
    }).join('');
    return '<div class="dag-fields"><div class="wide"><div class="hint">分支由出边标签自动生成，删除连线后对应分支自动失效。当前出边：' +
      esc(branches.join(' / ') || '（无，请先从本节点拖线到下游）') + '</div>' +
      '<table class="dag-out-table"><thead><tr><th>字段</th><th>运算符</th><th>比较值</th><th>匹配分支</th><th></th></tr></thead><tbody>' +
      rows + '</tbody></table></div><div class="row wide"><button type="button" class="btn sm" data-act="rule-add">+ 添加条件</button></div></div>';
  }

  function notifyHtml(n) {
    var ch = Array.isArray(n.config.channels) ? n.config.channels : [];
    var chText = ch.map(function (c) { return typeof c === 'string' ? c : (c.type || ''); }).join(',');
    return '<div class="dag-fields">' +
      '<label class="wide"><b>通知渠道（逗号分隔：dingtalk_bot / dingtalk_app / lark_bot / lark_app / wecom）</b>' +
      '<input data-cfg-channels="1" value="' + esc(chText) + '"></label>' +
      fieldHtml(n, ['trigger', '触发条件', 'select', ['error', 'dirty', 'ddl', 'always']]) +
      fieldHtml(n, ['rate_limit_sec', '频率上限（秒/次）', 'number']) +
      fieldHtml(n, ['template', '消息模板（支持 ${参数}）', 'textarea'], true) + '</div>';
  }

  /** 2026-11-24 FDL 数据转换：算子目录（与后端 DataTransformEngine::catalog 对齐） */
  var TRANSFORM_OPS = [
    ['field_settings', '字段设置'], ['filter', '数据过滤'], ['calc_column', '新增计算列'],
    ['split_column', '字段拆列'], ['split_row', '字段拆行'], ['group_aggregate', '分组汇总'],
    ['join', '数据关联'], ['compare', '数据比对'], ['union', '上下合并'],
    ['json_parse', 'JSON解析'], ['xml_parse', 'XML解析'], ['json_generate', 'JSON生成'],
    ['row_column', '行列转换'], ['value_replace', '值替换']
  ];
  var TRANSFORM_OP_DEFAULTS = {
    field_settings: { items: [{ source: 'id', target: 'ID', type: 'int' }] },
    filter: { logic: 'AND', items: [{ field: 'ID', op: 'gte', value: '1' }] },
    calc_column: { target: 'TOTAL', expression: '{amount} * 2' },
    split_column: { source: 'tags', delimiter: ',', targets: ['tag1', 'tag2'] },
    split_row: { source: 'tags', delimiter: ',', target: 'tag' },
    group_aggregate: { groupBy: ['ID'], aggregates: [{ field: 'amount', func: 'sum', target: 'AMOUNT_SUM' }] },
    join: { input: 'right', type: 'left', keys: [{ left: 'ID', right: 'ID' }], outputFields: [], renameSuffix: false },
    compare: { input: 'target', pk: ['ID'], fields: [], markField: 'fdl_comparison_type',
      values: { new: 'Added', removed: 'Removed', changed: 'Changed', same: 'Identical' },
      swap: false, rightFields: [], detail: false },
    union: { input: 'other', mode: 'all', mappingMode: 'name', columns: [], resultFields: [] },
    json_parse: { source: 'payload', path: 'data', fields: [] },
    xml_parse: { source: 'payload', rowXPath: 'root.item', fields: [], namespaces: {} },
    json_generate: { target: 'JSON_DATA', structure: { id: '{ID}', name: '{name}' }, wrapArray: false },
    row_column: { mode: 'columns_to_rows', columns: [], nameField: 'field', valueField: 'value' },
    value_replace: { fieldRules: [{ fields: [], resultMode: 'replace_original', ruleType: 'replace',
      ruleSource: 'inline', newColumnNames: {}, inline: { matchMode: 'exact', entries: [
        { source: { kind: 'custom', value: '' }, target: { kind: 'custom', value: '' } }] },
      noMatch: { policy: 'keep_original', customValue: '' }, globalRuleId: '' }] }
  };
  var TRANSFORM_OUTPUT_DEFAULTS = {
    db: { schema: 'public', table: '', writeMode: 'upsert', pk: [], preSqls: [], postSqls: [] },
    api: { name: 'API输出', method: 'POST', url: '', headers: {}, body: '', batchSize: 1, responseToParam: '' },
    file: { fileType: 'csv', folder: '', fileName: 'export', extension: 'csv', delimiter: ',',
            quote: '"', encoding: 'UTF-8', firstRowHeader: true, conflictPolicy: 'error', splitRows: 0 },
    param: { outputs: [{ param: 'value', column: 'ID', rowScope: 'first' }] }
  };

  function transformSourceHtml(n) {
    var s = (n.config.source && typeof n.config.source === 'object') ? n.config.source : {};
    var kind = String(s.kind || 'dataset');
    var h = '<div class="dag-fields">';
    h += fieldHtml(n, ['source.kind', '数据来源类型', 'select',
      ['db', 'api', 'dataset', 'file', 'dq_result']]);
    h += '<div class="wide"><span class="hint">FDL 数据转换支持 DB表输入 / API输入（RESTful、WebService、分页） / 文件输入（Excel、CSV、自定义） / 数据集输入；本地另加「检测结果输入」对接 dq_issue。</span></div>';
    if (kind === 'db') {
      h += fieldHtml(n, ['source.connection', '数据连接 code', 'text']);
      h += fieldHtml(n, ['source.configMode', '配置方式', 'select', ['sql', 'table']]);
      h += fieldHtml(n, ['source.sql', 'SQL（支持 ${参数}）', 'textarea']);
      h += fieldHtml(n, ['source.table', '选表', 'text']);
      h += fieldHtml(n, ['source.where', '数据过滤（不含 WHERE）', 'text']);
      h += fieldHtml(n, ['source.columns', '字段筛选（JSON 数组）', 'json']);
    } else if (kind === 'api') {
      h += '<div class="wide"><b>RESTful API / WebService</b></div>';
      h += fieldHtml(n, ['source.url', '接口地址', 'text']);
      h += fieldHtml(n, ['source.method', '请求方法', 'select', ['GET', 'POST', 'PUT', 'DELETE']]);
      h += fieldHtml(n, ['source.params', 'Query 参数（JSON 数组：[{name,value}]）', 'json']);
      h += fieldHtml(n, ['source.auth', '认证方式', 'select', ['none', 'basic', 'hmac']]);
      h += fieldHtml(n, ['source.headers', 'Headers（JSON 对象，支持 ${参数}）', 'json']);
      h += fieldHtml(n, ['source.body', 'Body（文本，支持 ${参数}）', 'textarea']);
      h += fieldHtml(n, ['source.responsePath', 'JSON 路径（点分，支持 $ 前缀）', 'text']);
      h += fieldHtml(n, ['source.tls', 'TLS（JSON：{"verify":true}）', 'json']);
      h += '<div class="row wide"><input id="dagWsdlUrlInput" value="' + esc(((s.webservice || {}).wsdlUrl) || '') + '" placeholder="WSDL URL（以 ?WSDL 结尾）" style="min-width:280px">' +
        '<button type="button" class="btn sm" data-act="transform-wsdl">导入 WebService 配置</button>' +
        '<span class="hint" id="dagWsdlHint">填入 WSDL URL 后导入；解析操作并生成 SOAP1.1 请求体骨架，把 ? 换成值或 ${参数}。</span></div>';
      h += '<div class="wide" id="dagWsdlBox"></div>';
      h += '<div class="wide"><b>分页取数（仅 JSON 响应）</b></div>';
      h += fieldHtml(n, ['source.paging.enabled', '开启分页取数', 'bool']);
      h += fieldHtml(n, ['source.paging.mode', '分页方式', 'select', ['pageNum', 'offset', 'cursor']]);
      h += fieldHtml(n, ['source.paging.param', '分页参数名', 'text']);
      h += fieldHtml(n, ['source.paging.initial', '初始值', 'text']);
      h += fieldHtml(n, ['source.paging.step', '增长间隔', 'number']);
      h += fieldHtml(n, ['source.paging.limit', '取数限制（最多循环次数）', 'number']);
      h += fieldHtml(n, ['source.paging.intervalSec', '最小调用间隔（秒）', 'number']);
      h += fieldHtml(n, ['source.paging.cursorPath', '游标更新路径（cursor 模式）', 'text']);
      h += fieldHtml(n, ['source.paging.end', '结束条件（JSON，见下方样例）', 'json']);
      h += '<div class="wide hint">结束条件样例：{"jsonPath":"has_more","op":"==","value":"false"}；也可用 "httpStatus":500,"httpStatusOp":">=" 或 "requestTimes":10。不能使用本页接口返回字段直接作为结束条件，需前置参数赋值输出为参数。</div>';
    } else if (kind === 'dataset') {
      h += fieldHtml(n, ['source.datasetType', '数据集类型', 'select',
        ['CSV', 'TXT', 'XML', '内置数据集', 'Excel']]);
      h += fieldHtml(n, ['source.dataset', '数据集名称', 'text']);
      h += fieldHtml(n, ['source.path', '文件路径', 'text']);
      h += fieldHtml(n, ['source.inlineContent', '内嵌文本（CSV/XML，预览用）', 'textarea']);
      h += fieldHtml(n, ['source.xmlContent', '内嵌 XML', 'textarea']);
      h += fieldHtml(n, ['source.rowXPath', 'XML 行节点路径', 'text']);
      h += fieldHtml(n, ['source.datasetRows', '内置数据行（JSON 数组）', 'json']);
      h += '<div class="wide hint">Excel 数据集（FineReport 设计器对象）本地无对应实体，不伪造；请在「文件输入」中使用 xlsx。</div>';
    } else if (kind === 'file') {
      h += fieldHtml(n, ['source.fileSource', '文件来源', 'select', ['local']]);
      h += fieldHtml(n, ['source.fileType', '文件类型', 'select', ['csv', 'tsv', 'txt', 'xlsx', 'custom']]);
      h += fieldHtml(n, ['source.readMode', '读取方式', 'select', ['single', 'folder']]);
      h += fieldHtml(n, ['source.path', '文件地址（支持 ${参数}）', 'text']);
      h += fieldHtml(n, ['source.folder', '文件夹地址', 'text']);
      h += fieldHtml(n, ['source.fileSuffix', '文件后缀筛选（逗号分隔）', 'text']);
      h += fieldHtml(n, ['source.recursive', '读取子文件夹', 'bool']);
      h += fieldHtml(n, ['source.allowRoot', '允许根目录（安全边界）', 'text']);
      h += fieldHtml(n, ['source.filters', '文件筛选（JSON 数组：[{field,op,value}]）', 'json']);
      h += fieldHtml(n, ['source.builtins', '内置字段（JSON：["fileName","filePath","lastModifiedTime","sheetName"]）', 'json']);
      h += fieldHtml(n, ['source.sheetMode', 'Sheet 筛选', 'select', ['first', 'names', 'all', 'condition']]);
      h += fieldHtml(n, ['source.sheets', 'Sheet 名称（JSON 数组）', 'json']);
      h += fieldHtml(n, ['source.sheetCondition', 'Sheet 名称包含（条件模式，支持参数）', 'text']);
      h += fieldHtml(n, ['source.encoding', '编码', 'select', ['UTF-8', 'GBK']]);
      h += fieldHtml(n, ['source.delimiter', '列分隔符', 'text']);
      h += fieldHtml(n, ['source.quote', '文本限定符', 'text']);
      h += fieldHtml(n, ['source.hasHeader', '首行为字段名', 'bool']);
      h += fieldHtml(n, ['source.startRow', '读取起始行', 'number']);
      h += fieldHtml(n, ['source.endRow', '读取结束行（0=不限）', 'number']);
      h += fieldHtml(n, ['source.inlineContent', '内嵌文本（单文件预览用）', 'textarea']);
      h += fieldHtml(n, ['source.tolerance', '容错机制（单文件失败继续）', 'bool']);
      h += '<div class="wide hint">FTP/SFTP/S3/SMB、.xls、加密 Excel 本地未实现，运行明确报错；多文件合并最多 20 个文件（对齐 FDL）。</div>';
    } else {
      h += '<div class="wide hint">检测结果输入读取本地 dq_issue 表，字段语义对齐 FDL「质量任务问题清单」。</div>';
      ['run_id', 'rule_id', 'severity', 'field', 'status', 'dimension'].forEach(function (k) {
        h += fieldHtml(n, ['source.' + k, k, 'text']);
      });
    }
    h += '<div class="row wide"><button type="button" class="btn sm" data-act="transform-preview">数据预览</button>' +
      '<span class="hint" id="dagTransformPreviewHint">只读取数 + 算子链结果，不写库、不调用输出。</span></div>' +
      '<div class="wide" id="dagTransformPreviewBox"></div></div>';
    return h;
  }

  /** 6 篇文档（比对/合并/关联）结构化配置：字段绑定 data-op-struct + data-op-key */
  function opStructHtml(type, cfg, i) {
    var c = (cfg && typeof cfg === 'object') ? cfg : {};
    function field(key, label, kind, opts, wide) {
      var v = c[key];
      var pm = /^([A-Za-z_][\w]*)\[(\d+)\]\.(.+)$/.exec(key);
      if (pm) {
        var arr = Array.isArray(c[pm[1]]) ? c[pm[1]] : [];
        var item = arr[Number(pm[2])];
        v = item && typeof item === 'object' ? item[pm[3]] : undefined;
        if ((pm[3] === 'fields' || pm[3] === 'input') && Array.isArray(v)) { v = v.join(','); }
      }
      var attr = 'data-op-struct="' + i + '" data-op-key="' + esc(key) + '" data-op-kind="' + kind + '"';
      var s = '<label' + (wide ? ' class="wide"' : '') + '><b>' + esc(label) + '</b>';
      if (kind === 'bool') {
        return '<label class="row"><input type="checkbox" ' + attr + (v ? ' checked' : '') + '> <b>' + esc(label) + '</b></label>';
      }
      if (kind === 'select') {
        s += '<select ' + attr + '>' + opts.map(function (o) {
          return '<option value="' + esc(o[0]) + '"' + (String(v) === String(o[0]) ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
        }).join('') + '</select>';
      } else if (kind === 'json') {
        s += '<textarea ' + attr + '>' + esc(typeof v === 'string' ? v : JSON.stringify(v == null ? [] : v, null, 1)) + '</textarea>';
      } else {
        s += '<input type="text" ' + attr + ' value="' + esc(v == null ? '' : String(v)) + '">';
      }
      return s + '</label>';
    }
    var h = '<div class="dag-fields op-struct" style="border-top:1px dashed #e3e8ef;margin-top:6px;padding-top:8px">';
    if (type === 'join') {
      h += '<div class="row wide"><b>关联设置（doc-view-35/45）</b></div>';
      h += field('type', '关联方式', 'select', [['left', '左连接 LEFT'], ['right', '右连接 RIGHT'], ['inner', '内连接 INNER'], ['full', '全外连接 FULL']]);
      h += field('input', '右表（具名输入，多个用逗号分隔）', 'text', null, true);
      h += field('keys', '连接字段（多字段「且」）：[{"left":"姓名","right":"name"}]', 'json', null, true);
      h += field('outputFields', '输出字段白名单（JSON 数组，空=全部）', 'json', null, true);
      h += field('renameSuffix', '同名字段自动加后缀 column1/2', 'bool');
      h += '<div class="wide dag-hint">多表关联：右表填多个具名输入名（逗号分隔），左表自动取上一步关联结果。旧字段 leftKey/rightKey/prefix 仍兼容。</div>';
    } else if (type === 'compare') {
      h += '<div class="row wide"><b>比对设置（doc-view-456/12/476）</b></div>';
      h += field('input', '比对表（具名输入）', 'text');
      h += field('markField', '标记列', 'text');
      h += field('pk', '主键映射（JSON 数组，可多字段）', 'json', null, true);
      h += field('fields', '比对字段（JSON 数组，空=非主键全字段）', 'json', null, true);
      h += field('values', '标识关系（JSON，可自定义值）', 'json', null, true);
      h += field('rightFields', '比对表返回字段（JSON 数组，如 _id）', 'json', null, true);
      h += field('swap', '一键互换比对源', 'bool');
      h += field('detail', '输出比对详情统计', 'bool');
      h += '<div class="wide dag-hint">默认标识：Identical/Changed/Added/Removed。比对后接「数据过滤」按 fdl_comparison_type 分流，或用「数据分发」+两路输出实现逻辑删除与时间列更新。</div>';
    } else if (type === 'union') {
      h += '<div class="row wide"><b>合并设置（doc-view-562）</b></div>';
      h += field('mode', '合并方式', 'select', [['all', '合并不去重'], ['distinct', '合并去重']]);
      h += field('mappingMode', '映射方式', 'select', [['name', '同名映射'], ['order', '顺序映射'], ['custom', '手动映射']]);
      h += field('input', '合并表（具名输入，多个用逗号分隔）', 'text', null, true);
      h += field('resultFields', '合并结果字段重命名（JSON 数组）', 'json', null, true);
      h += field('columns', '手动映射：[{"name":"结果列","sources":{"表名":"源字段"}}]', 'json', null, true);
      h += '<div class="wide dag-hint">手动映射可将某表字段映射为「空」以不合并；无对应字段自动填 null。结果字段名修改后不受源字段变化影响。</div>';
    } else if (type === 'value_replace') {
      var frs = Array.isArray(c.fieldRules) ? c.fieldRules : [];
      h += '<div class="row wide"><b>值替换设置（doc-view-574/846）</b></div>';
      frs.forEach(function (fr, k) {
        if (!fr || typeof fr !== 'object') { return; }
        h += '<div class="wide op-fr" style="border:1px solid #e3e8ef;border-radius:4px;padding:6px;margin:6px 0">';
        h += '<b>字段组 ' + (k + 1) + '</b>';
        h += field('fieldRules[' + k + '].fields', '待替换字段（逗号分隔，多个字段共用本组规则）', 'text', null, true);
        h += field('fieldRules[' + k + '].resultMode', '替换结果处理', 'select',
          [['replace_original', '替换原列'], ['add_column', '新增对应列']]);
        h += field('fieldRules[' + k + '].newColumnNames', '新增列列名（JSON：{"原字段":"新列名"}，默认 原字段_替换）', 'json', null, true);
        h += field('fieldRules[' + k + '].ruleType', '规则类型', 'select',
          [['replace', '替换规则'], ['encrypt', '加解密规则'], ['formula', '公式规则']]);
        h += field('fieldRules[' + k + '].ruleSource', '规则来源', 'select',
          [['inline', '新建规则'], ['global', '引用全局清洗规则']]);
        h += field('fieldRules[' + k + '].globalRuleId', '全局规则 ID 或名称（规则来源=global 时必填）', 'text', null, true);
        h += field('fieldRules[' + k + '].inline', '新建替换规则（JSON：{"matchMode":"exact|partial","entries":[{"source":{"kind":"custom","value":"优秀"},"target":{"kind":"custom","value":"5"}}]}）', 'json', null, true);
        h += field('fieldRules[' + k + '].noMatch', '不满足替换的值（JSON：{"policy":"keep_original|custom|empty_string|null_value","customValue":""}）', 'json', null, true);
        h += '</div>';
      });
      h += '<div class="row wide"><button type="button" class="btn sm" data-act="vr-group-add" data-idx="' + i + '">+ 添加字段组</button>' +
           '<span class="hint">一组可同时替换多个字段；不同设置请添加多组。</span></div>';
      h += '<div class="wide dag-hint">替换结果恒为文本；加解密/公式规则只能引用全局清洗规则；输入字符串 "null" 不等于 NULL 值。高级 JSON 可直接编辑 fieldRules 全量结构。</div>';
    }
    return h + '</div>';
  }

  function transformOperatorsHtml(n) {
    var ops = Array.isArray(n.config.operators) ? n.config.operators : [];
    var rows = ops.map(function (op, i) {
      var typ = String(op.type || 'field_settings');
      var label = ''; TRANSFORM_OPS.forEach(function (x) { if (x[0] === typ) label = x[1]; });
      return '<tr>' +
        '<td><select data-op-type="' + i + '">' + TRANSFORM_OPS.map(function (x) {
          return '<option value="' + x[0] + '"' + (typ === x[0] ? ' selected' : '') + '>' + x[1] + '</option>';
        }).join('') + '</select></td>' +
        '<td><input data-op-name="' + i + '" value="' + esc(op.name || label) + '"></td>' +
        '<td><input type="checkbox" data-op-enabled="' + i + '"' + (op.enabled !== false ? ' checked' : '') + '></td>' +
        '<td><button type="button" class="btn sm" data-act="op-up" data-idx="' + i + '">↑</button> ' +
        '<button type="button" class="btn sm" data-act="op-down" data-idx="' + i + '">↓</button> ' +
        '<button type="button" class="btn sm danger" data-act="op-del" data-idx="' + i + '">删</button></td></tr>' +
        '<tr><td colspan="4"><textarea data-op-cfg="' + i + '" style="min-height:62px">' +
        esc(typeof op.config === 'string' ? op.config : JSON.stringify(op.config || {}, null, 1)) + '</textarea>' +
        '<div class="hint">' + esc({
          field_settings: 'items: [{source,target,type,drop}]；type 支持 int/long/float/double/varchar/date/timestamp',
          filter: 'logic: AND/OR；items: [{field,op,value}]；op: eq/ne/gt/gte/lt/lte/contains/empty/not_empty/in/regex',
          calc_column: 'target: 新列名；expression: 如 {amount} * 2 或 now()（当次运行时间），可用 abs/round/if/concat 等白名单函数',
          split_column: 'source、delimiter、targets: ["列1","列2"]',
          split_row: 'source、delimiter、target',
          group_aggregate: 'groupBy: ["字段"]；aggregates: [{field,func,target}]，func=count/sum/avg/min/max',
          join: '高级 JSON：input 可为数组；keys 多字段；outputFields 白名单；renameSuffix 同名字段后缀',
          compare: '高级 JSON：swap 互换；rightFields 返回字段；values 自定义标识；detail 详情统计',
          union: '高级 JSON：mode 去重；mappingMode 映射；columns 手动映射；resultFields 重命名',
          json_parse: 'source、path（点分，可省略 $）；fields: [{path,target,type}]，空=自动展开',
          xml_parse: 'source、rowXPath、fields: [{path,target,type}]、namespaces: {p:"uri"}',
          json_generate: 'target、structure: 嵌套对象，值用 {字段} 引用；wrapArray: true 时生成 JSON 数组',
          row_column: 'mode: columns_to_rows / rows_to_columns；columns 或 groupBy/nameField/valueField',
          value_replace: 'fieldRules: [{fields:["字段"],resultMode:"replace_original|add_column",ruleType:"replace|encrypt|formula",ruleSource:"inline|global",globalRuleId:"",newColumnNames:{},inline:{matchMode:"exact|partial",entries:[{source:{kind:"custom",value:""},target:{kind:"custom",value:""}}]},noMatch:{policy:"keep_original|custom|empty_string|null_value",customValue:""}}]；替换结果为文本；加解密/公式须引用全局清洗规则'
        }[typ] || '') + '</div>' +
        (typ === 'join' || typ === 'compare' || typ === 'union' || typ === 'value_replace' ? opStructHtml(typ, op.config, i) : '') +
        '</td></tr>';
    }).join('');
    return '<div class="dag-fields"><div class="wide hint">数据转换算子按表格顺序执行；每个算子的配置用 JSON 描述，与后端执行引擎逐项对应。点击「算子说明」查看全部算子。</div>' +
      '<div class="row wide"><button type="button" class="btn sm" data-act="op-add">+ 添加算子</button>' +
      '<button type="button" class="btn sm" data-act="transform-help">算子说明</button></div>' +
      (rows ? '<table class="dag-out-table"><thead><tr><th>算子</th><th>名称</th><th>启用</th><th>操作</th></tr></thead><tbody>' + rows + '</tbody></table>'
        : '<div class="wide hint">暂无算子，来源数据将原样输出到下游。</div>') + '</div>';
  }

  function transformDistributionHtml(n) {
    var d = (n.config.distribution && typeof n.config.distribution === 'object') ? n.config.distribution : {};
    var branches = Array.isArray(d.branches) ? d.branches : [];
    var rows = branches.map(function (b, i) {
      return '<tr><td><input data-br-name="' + i + '" value="' + esc(b.name || '') + '"></td>' +
        '<td><input data-br-columns="' + i + '" value="' + esc((b.columns || []).join(',')) + '" placeholder="逗号分隔字段"></td>' +
        '<td><input data-br-output="' + i + '" value="' + esc(b.output || '') + '"></td>' +
        '<td><textarea data-br-cfg="' + i + '" style="min-height:46px">' + esc(JSON.stringify(b.conditions || {})) + '</textarea></td>' +
        '<td><button type="button" class="btn sm danger" data-act="br-del" data-idx="' + i + '">删</button></td></tr>';
    }).join('');
    return '<div class="dag-fields">' + fieldHtml(n, ['distribution.enabled', '启用数据分发', 'bool']) +
      '<div class="wide hint">分发条件 JSON 与「数据过滤」一致：{"logic":"AND","items":[{"field":"type","op":"eq","value":"A"}]}。输出节点名对应「数据输出」页签里的输出名称。</div>' +
      '<table class="dag-out-table"><thead><tr><th>分支名</th><th>分发字段</th><th>输出节点</th><th>条件（JSON）</th><th></th></tr></thead><tbody>' +
      rows + '</tbody></table><div class="row wide"><button type="button" class="btn sm" data-act="br-add">+ 添加分支</button></div></div>';
  }

  function transformOutputsHtml(n) {
    var outs = Array.isArray(n.config.outputs) ? n.config.outputs : [];
    var rows = outs.map(function (o, i) {
      var type = String(o.type || 'db');
      return '<tr><td><input data-out-name="' + i + '" value="' + esc(o.name || '') + '"></td>' +
        '<td><select data-out-type="' + i + '">' + ['db', 'api', 'file', 'param'].map(function (t) {
          return '<option value="' + t + '"' + (type === t ? ' selected' : '') + '>' + t + '</option>';
        }).join('') + '</select></td>' +
        '<td><input data-out-branch="' + i + '" value="' + esc(o.branch || '') + '" placeholder="分发分支名（空=主流）"></td>' +
        '<td><button type="button" class="btn sm danger" data-act="out-t-del" data-idx="' + i + '">删</button></td></tr>' +
        '<tr><td colspan="4"><textarea data-out-cfg="' + i + '" style="min-height:70px">' +
        esc(typeof o.config === 'string' ? o.config : JSON.stringify(o.config || {}, null, 1)) + '</textarea></td></tr>';
    }).join('');
    return '<div class="dag-fields"><div class="wide hint">每条数据流以输入开始、以输出结束。DB 输出复用事务/写入方式；API 输出支持逐行或批量；文件输出支持 CSV/Excel/自定义；参数输出供下游步骤引用。</div>' +
      '<div class="row wide"><button type="button" class="btn sm" data-act="out-t-add">+ 添加输出</button></div>' +
      (rows ? '<table class="dag-out-table"><thead><tr><th>输出名</th><th>类型</th><th>分支</th><th></th></tr></thead><tbody>' + rows + '</tbody></table>'
        : '<div class="wide hint">暂无输出节点，本节点仅做内存转换。</div>') + '</div>';
  }

  // ── SQL 脚本节点：数据源下拉 + 只读试运行（2026-11-24） ──
  var SQL_DRIVERS = ['sqlite', 'pgsql', 'mysql', 'mssql'];
  var sqlSources = [], sqlSourcesLoaded = false, sqlSourcesLoading = false, sqlSourcesAttempted = false, sqlSourceWaiters = [];
  function usableSqlSource(s) {
    return SQL_DRIVERS.indexOf(String((s && (s.driver || s.type)) || '').toLowerCase()) >= 0;
  }
  function loadSqlSources(force, cb) {
    if (sqlSourcesLoaded && !force) { if (cb) cb(); return; }
    if (sqlSourcesLoading) { if (cb) sqlSourceWaiters.push(cb); return; }
    sqlSourcesLoading = true; sqlSourcesAttempted = true;
    var done = function () {
      sqlSourcesLoading = false;
      var waiting = sqlSourceWaiters.splice(0);
      waiting.forEach(function (f) { f(); });
      if (cb) cb();
    };
    fetch('/api/datasource/list', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j && j.ok && Array.isArray(j.data)) {
          sqlSources = j.data.filter(usableSqlSource);
          sqlSourcesLoaded = true;
        } else { status('数据源列表读取失败：' + ((j && j.error) || '未知错误')); }
        done();
      })
      .catch(function () { status('数据源列表读取失败（网络异常）'); done(); });
  }
  function sqlSourceByCode(code) {
    for (var i = 0; i < sqlSources.length; i++) { if (sqlSources[i].code === code) return sqlSources[i]; }
    return null;
  }
  function sqlSourceOptions(cur) {
    var opts = sqlSources.slice().sort(function (a, b) { return String(a.code).localeCompare(String(b.code)); })
      .map(function (s) {
        return '<option value="' + esc(s.code) + '"' + (s.code === cur ? ' selected' : '') + '>' +
          esc(String(s.name || s.code) + '（' + String(s.driver || s.type) + ' · ' + s.code + '）') + '</option>';
      }).join('');
    if (cur && !sqlSourceByCode(cur)) {
      opts = '<option value="' + esc(cur) + '" selected>当前：' + esc(cur) + '（不在可选列表）</option>' + opts;
    }
    return opts;
  }
  function sqlScriptHtml(n) {
    var cfg = n.config || {};
    var code = String(cfg.connection || '');
    var src = sqlSourceByCode(code);
    var srcCfg = (src && typeof src.config === 'object') ? src.config : {};
    var sample = {
      sqlite: 'select * from your_table limit 100',
      pgsql: 'select code, name from public.material limit 100',
      mysql: 'select code, name from material limit 100',
      mssql: 'select top 100 MaterialCode, Name from dbo.Material'
    }[src ? String(src.driver || '') : ''] || 'select 1 as ok';
    var info = src
      ? '<div class="dag-hint">已选数据源：<b>' + esc(src.name || src.code) + '</b>（' +
        esc(String(src.driver || src.type)) + ' · ' + esc(src.code) + ' · ' + esc(String(src.status || '')) +
        '）｜写权限：' + (!srcCfg.allow_write ? '未开启（写语句会被拒绝）' : '已开启 allow_write') +
        (srcCfg.path ? '｜库文件：' + esc(String(srcCfg.path)) :
          (srcCfg.host ? '｜主机：' + esc(String(srcCfg.host)) : '')) + '</div>'
      : (code ? '<div class="dag-hint">当前连接的 ' + esc(code) + ' 不在可用列表中，请刷新数据源或改选。</div>'
              : '<div class="dag-hint">请选择已配置的数据源（仅 sqlite/pgsql/mysql/mssql）；凭据由数据源统一维护，SQL 中不填口令。</div>');
    var h = '<div class="dag-fields">' + info +
      '<div class="row wide"><select data-act="sql-connection" class="sql-conn-select">' + sqlSourceOptions(code) + '</select>' +
      '<button type="button" class="btn sm ghost" data-act="sql-source-refresh">刷新数据源</button></div>' +
      fieldHtml(n, ['sql_type', '语句类型', 'select', ['singleSql', 'multipleSql']]) +
      fieldHtml(n, ['sql', 'SQL（支持 ${参数} 占位符绑定；多条用分号分隔）', 'textarea']) +
      '<div class="wide dag-hint">示例：' + esc(sample) + '。仅允许 SELECT/INSERT/UPDATE/DELETE/WITH；UPDATE/DELETE 必须带 WHERE；DDL 与明文口令被拒绝。写语句需数据源开启 allow_write。</div>' +
      '<div class="row wide"><button type="button" class="btn sm" data-act="sql-preview">只读试运行</button>' +
      '<span class="hint" id="dagSqlPreviewHint">仅执行 SELECT/WITH，最多取 50 行，不修改数据；参数来自任务参数与节点调试值。</span></div>' +
      '<div class="wide" id="dagSqlPreviewBox"></div></div>';
    return h;
  }
  function runSqlPreview() {
    var n = selectedNode ? nodeById(selectedNode) : null;
    if (!n || n.type !== 'sql_script') { toastMsg('请先选中 SQL 脚本节点'); return; }
    var code = String(n.config.connection || '').trim(), sql = String(n.config.sql || '');
    if (!code || !sql.trim()) { toastMsg('请先选择数据源并填写 SQL'); return; }
    var hint = $('dagSqlPreviewHint'), box = $('dagSqlPreviewBox');
    if (hint) hint.textContent = '试运行中…';
    var params = {};
    (n.config.outputs || []).forEach(function (o) { if (o && o.param && o.debugValue !== undefined) params[o.param] = o.debugValue; });
    var payload = withExtra({ task_code: ($('t-code') ? $('t-code').value.trim() : ''),
      connection: code, sql: sql, params: params, limit: 50 });
    fetch(CFG.previewSqlUrl, {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload)
    }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) {
        if (hint) hint.textContent = '试运行失败：' + (j.error || '未知错误');
        if (box) box.innerHTML = '<div class="dag-hint">试运行失败：' + esc(String(j.error || '未知错误')) + '</div>';
        toastMsg('试运行失败：' + (j.error || '')); return;
      }
      if (hint) hint.textContent = '试运行成功：' + j.rowCount + ' 行' + (j.truncated ? '（已截断至 ' + j.limit + ' 行）' : '');
      if (box) {
        var cols = j.columns || [], rows = j.rows || [];
        box.innerHTML = cols.length
          ? '<table class="dag-out-table"><thead><tr>' + cols.map(function (c) { return '<th>' + esc(c) + '</th>'; }).join('') +
            '</tr></thead><tbody>' + rows.map(function (r) {
              return '<tr>' + cols.map(function (c) { return '<td>' + esc(r[c] == null ? '' : String(r[c])) + '</td>'; }).join('') + '</tr>';
            }).join('') + '</tbody></table>'
          : '<div class="dag-hint">语句执行成功，无返回列。</div>';
      }
    }).catch(function (e) {
      if (hint) hint.textContent = '试运行失败：' + e.message;
      if (box) box.innerHTML = '<div class="dag-hint">试运行失败：' + esc(e.message) + '</div>';
    });
  }

  /** 表单式连线管理：不依赖像素命中，可精确改接起点/终点 */
  function nodeOptionHtml(selectedId) {
    return nodes.slice().sort(function (a, b) { return Number(a.seq) - Number(b.seq); }).map(function (n) {
      var scope = n.parent ? 'L' + (depthOf(n) + 1) + ' 子流程' : '顶层';
      return '<option value="' + esc(n.id) + '"' + (n.id === selectedId ? ' selected' : '') + '>' +
        esc(n.seq + '. ' + n.name + '（' + scope + '）') + '</option>';
    }).join('');
  }
  function condOptionsHtml(cur) {
    var v = (cur || 'ON_SUCCESS');
    return EDGE_CONDS.map(function (c) {
      return '<option value="' + c.value + '"' + (v === c.value ? ' selected' : '') + '>' + c.label + '</option>';
    }).join('');
  }
  function linkManagerHtml() {
    var h = '<div class="dag-linkmgr">' +
      '<div class="lm-head"><b>连线管理</b><button type="button" class="btn sm ghost" data-act="lm-close">关闭</button>' +
      '<span class="hint">表单方式新增/改接，跨循环体与成环会被拒绝；保存后写入 depends_on。</span></div>';
    if (nodes.length < 2) {
      h += '<div class="lm-empty">画布至少需要两个节点才能建立连线。</div></div>';
      return h;
    }
    h += '<div class="lm-add"><span>起点</span><select id="lmFrom">' + nodeOptionHtml(nodes[0].id) + '</select>' +
      '<span>→ 终点</span><select id="lmTo">' + nodeOptionHtml(nodes[1].id) + '</select>' +
      '<span>标签</span><input id="lmLabel" type="text" placeholder="分支名（可选）">' +
      '<span>条件</span><select id="lmCond">' + condOptionsHtml('ON_SUCCESS') + '</select>' +
      '<button type="button" class="btn sm" data-act="lm-add">新增连线</button></div>';
    if (!edges.length) {
      h += '<div class="lm-empty">暂无连线。也可用节点端口拖拽连线：出端口拖到下游、入端口拖到上游。</div>';
    } else {
      h += '<table class="lm-table"><thead><tr><th>起点</th><th>终点</th><th>标签</th><th>执行条件</th><th>启用</th><th>操作</th></tr></thead><tbody>' +
        edges.map(function (e) {
          return '<tr><td><select data-act="lm-edit" data-edge="' + e.id + '" data-field="from">' + nodeOptionHtml(e.from) + '</select></td>' +
            '<td><select data-act="lm-edit" data-edge="' + e.id + '" data-field="to">' + nodeOptionHtml(e.to) + '</select></td>' +
            '<td><input type="text" data-act="lm-label" data-edge="' + e.id + '" value="' + esc(e.label) + '"></td>' +
            '<td><select data-act="lm-condition" data-edge="' + e.id + '">' + condOptionsHtml(e.condition) + '</select></td>' +
            '<td><label class="lm-cb"><input type="checkbox" data-act="lm-enabled" data-edge="' + e.id + '"' + (e.enabled !== false ? ' checked' : '') + '> 启用</label></td>' +
            '<td><button type="button" class="btn sm danger" data-act="lm-del" data-edge="' + e.id + '">删</button></td></tr>';
        }).join('') + '</tbody></table>';
    }
    return h + '</div>';
  }

  function propsHtml() {
    var box = $('dagProps');
    if (!box) return;
    if (showLinkMgr) {
      box.innerHTML = linkManagerHtml();
      if ($('dagInspectorHint')) $('dagInspectorHint').textContent = '连线管理 · 共 ' + edges.length + ' 条';
      return;
    }
    function fieldText(label, act, value) {
      return '<label><b>' + esc(label) + '</b><input type="text" data-act="' + act + '" value="' + esc(value) + '"></label>';
    }
    var hint = $('dagInspectorHint');
    var h = '';
    if (selectedEdge) {
      var e = edgeById(selectedEdge);
      if (e) {
        var a = nodeById(e.from), b = nodeById(e.to);
        h += '<div class="dag-fields"><div class="wide dag-hint">' + esc(a ? a.name : '?') + ' → ' + esc(b ? b.name : '?') + '</div>' +
          '<label class="wide"><b>标签 / 分支名（条件分支按此生成）</b><input type="text" data-act="edge-label" value="' + esc(e.label) + '"></label>' +
          '<div class="wide"><b>执行状态（对齐 FDL lineCondition）</b><div class="dag-cond-picker">' +
          EDGE_CONDS.map(function (c) {
            return '<button type="button" class="btn sm cond-btn ' + c.cls +
              (((e.condition || 'ON_SUCCESS') === c.value) ? ' on' : '') +
              '" data-act="edge-cond" data-cond="' + c.value + '">' + c.label + '</button>';
          }).join('') + '</div></div>' +
          '<label class="row"><input type="checkbox" data-act="edge-enabled" ' + (e.enabled !== false ? 'checked' : '') + '> <b>启用（执行依赖）</b></label>' +
          '<div class="row wide"><button type="button" class="btn danger sm" data-act="edge-del">删除连线</button>' +
          '<span class="hint">蓝实线=无条件 / 绿实线=成功 / 红虚线=失败；灰淡线=禁用。选中连线后按 Del 或 Backspace 可删除。禁用线不进入 depends_on。</span></div></div>';
        if (hint) { hint.textContent = '连线 ' + (a ? a.name : '?') + ' → ' + (b ? b.name : '?'); }
      }
    } else if (selectedNode) {
      var n = nodeById(selectedNode);
      if (n) {
        var tabs = tabsFor(n.type);
        var found = false;
        for (var ti = 0; ti < tabs.length; ti++) { if (tabs[ti].tab === activeTab) { found = true; break; } }
        if (!found) { activeTab = tabs[0].tab; }
        h += '<div class="dag-tabs">' + tabs.map(function (t) {
          return '<div class="dag-tab' + (t.tab === activeTab ? ' on' : '') + '" data-tab="' + esc(t.tab) + '">' + esc(t.tab) + '</div>';
        }).join('') + '</div>';
        if (activeTab === '节点信息') {
          var ins = edges.filter(function (x) { return x.to === n.id; });
          var outs = edges.filter(function (x) { return x.from === n.id; });
          h += '<div class="dag-fields">' + fieldText('名称', 'node-name', n.name) +
            '<label><b>类型</b><select data-act="node-type">' + TYPES.map(function (t) {
              return '<option value="' + t.type + '"' + (t.type === n.type ? ' selected' : '') + '>' + t.name + '</option>';
            }).join('') + '</select></label>' +
            '<label><b>序号 seq</b><input type="number" data-act="node-seq" value="' + esc(n.seq) + '" min="1"></label>' +
            '<label class="row"><input type="checkbox" data-act="node-enabled" ' + (n.enabled !== false ? 'checked' : '') + '> <b>启用该节点</b></label>' +
            '<div class="row wide"><button type="button" class="btn sm" data-act="start-link">连到下游…</button>' +
            '<button type="button" class="btn sm" data-act="start-link-in">连到上游…</button>' +
            '<button type="button" class="btn sm ghost" data-act="lm-open">连线管理</button>' +
            (n.type === 'data_transform' ? '<button type="button" class="btn sm" data-act="transform-open-sub">进入算子画布（也可双击节点）</button>' : '') +
            '<button type="button" class="btn sm danger" data-act="node-del">删除节点</button>' +
            '<span class="hint">入边 ' + ins.length + ' / 出边 ' + outs.length + '；也可直接拖右侧圆点到下游、左侧圆点到上游。</span></div>' +
            (n.parent
              ? '<div class="row wide"><span class="hint">所属循环体：' + esc((nodeById(n.parent) || {}).name || n.parent) +
                '（相对坐标 ' + Math.round(n.ui.x) + ', ' + Math.round(n.ui.y) + '）</span>' +
                '<button type="button" class="btn sm" data-act="node-unchain">移出到顶层</button></div>'
              : '<div class="row wide"><span class="hint">顶层节点 · 画布坐标 ' +
                Math.round(n.ui.x) + ', ' + Math.round(n.ui.y) + '</span></div>') +
            (isContainer(n) ? '<div class="row wide"><span class="hint">容器尺寸 ' + Math.round(n.ui.w) + ' × ' + Math.round(n.ui.h) +
              ' px（拖动右下角调整），内含 ' + childrenOf(n.id).length + ' 个直接子节点</span></div>' : '') +
            '</div>';
        } else if (activeTab === '高级') {
          h += '<div class="dag-fields"><label class="wide"><b>配置 JSON（高级模式，修改后立即生效）</b>' +
            '<textarea style="min-height:150px" data-act="node-config">' + esc(JSON.stringify(n.config, null, 2)) + '</textarea></label></div>';
        } else if (activeTab === '输出参数') {
          h += outputsHtml(n);
          if (n.type === 'param_assignment') {
            h += '<div class="row wide"><button type="button" class="btn sm" data-act="param-preview">参数预览</button>' +
              '<span class="hint" id="dagPreviewHint">预览成功后自动选取前5个值填入对应参数的调试值（未改任务保存状态）。</span></div>';
          }
        } else if (activeTab === '条件配置') {
          h += conditionHtml(n);
        } else if (activeTab === '通知配置') {
          h += notifyHtml(n);
        } else if (activeTab === 'SQL脚本' && n.type === 'sql_script') {
          if (!sqlSourcesAttempted) {
            loadSqlSources(false, function () {
              if (selectedNode === n.id && activeTab === 'SQL脚本') propsHtml();
            });
          }
          h += sqlScriptHtml(n);
        } else if (activeTab === '数据去向与映射' && n.type === 'data_sync') {
          h += syncMappingHtml(n);
        } else if (activeTab === '数据来源' && n.type === 'data_sync') {
          h += syncSourceHtml(n);
        } else if (activeTab === '写入方式' && n.type === 'data_sync') {
          h += syncWriteHtml(n);
        } else if (activeTab === '数据输入' && n.type === 'data_transform') {
          h += transformSourceHtml(n);
        } else if (activeTab === '转换算子' && n.type === 'data_transform') {
          h += transformOperatorsHtml(n);
        } else if (activeTab === '数据分发' && n.type === 'data_transform') {
          h += transformDistributionHtml(n);
        } else if (activeTab === '数据输出' && n.type === 'data_transform') {
          h += transformOutputsHtml(n);
        } else if (activeTab === '循环体' && n.type === 'loop') {
          h += loopBodyHtml(n);
        } else {
          var defs = [];
          var list = TAB_DEFS[n.type] || [];
          for (var j = 0; j < list.length; j++) { if (list[j].tab === activeTab) { defs = list[j].fields || []; break; } }
          h += '<div class="dag-fields">' + defs.map(function (d) { return fieldHtml(n, d); }).join('') + '</div>';
          if (n.type === 'loop' && activeTab === '循环配置') { h += loopSourceHtml(n); }
          if (n.type === 'param_assignment' && activeTab === '数据来源') {
            h += '<div class="row wide"><button type="button" class="btn sm" data-act="data-preview">' +
              '数据预览</button><span class="hint" id="dagPreviewHint">只读预览当前 SQL 的结果集（前5行），不会运行或保存任务。</span></div>' +
              '<div class="wide" id="dagPreviewBox"></div>';
          }
        }
        if (hint) { hint.textContent = n.seq + '. ' + n.name + ' · ' + n.type + ' · ' + activeTab; }
      }
    }
    if (!h) {
      h = '<div class="dag-hint" style="padding:12px">点击画布节点或连线后，在此按页签查看与配置。<br>左侧选择组件添加节点；节点右侧圆点拖拽连线。</div>';
      if (hint) { hint.textContent = '未选中节点'; }
    }
    box.innerHTML = h;
    syncWriteToggle();
  }

  function edgeRow(e) {
    var other = nodeById(e.from === selectedNode ? e.to : e.from);
    return '<div class="edge-item"><div class="row muted">' + (e.from === selectedNode ? '出 → ' : '入 ← ') + esc(other ? other.name : '?') + '</div>' +
      '<div class="row"><input type="text" data-edge-label="' + e.id + '" value="' + esc(e.label) + '" placeholder="标签/说明">' +
      '<button type="button" class="btn sm danger" data-edge-del="' + e.id + '">删</button></div></div>';
  }

  function render() { renderNodes(); renderEdges(); propsHtml(); }

  function renderCanvasOnly() { renderNodes(); renderEdges(); }

  /** 单节点→step（递归：循环容器的 children 写入 config.body，运行期 PipelineRunner 直接可读） */
  function stepForNode(n) {
    var cfg = clone(n.config || {});
    var incoming = edges.filter(function (e) { return e.to === n.id; }).map(function (e) {
      var a = nodeById(e.from);
      return { from: a ? Number(a.seq) : 0, to: Number(n.seq), label: e.label || '',
               enabled: e.enabled !== false, condition: e.condition || 'ON_SUCCESS' };
    }).filter(function (x) { return x.from > 0; });
    cfg._ui = {
      x: Math.round(n.ui.x), y: Math.round(n.ui.y),
      icon: n.ui.icon || typeMeta(n.type).icon,
      color: n.ui.color || typeMeta(n.type).color,
      w: isContainer(n) ? Math.round(n.ui.w) : 0,
      h: isContainer(n) ? Math.round(n.ui.h) : 0,
      // parent 用稳定 seq 而非运行时随机 id，保证导出快照可复现
      parent: n.parent && nodeById(n.parent) ? Number(nodeById(n.parent).seq) : 0,
      edges: incoming
    };
    var depends = incoming.filter(function (x) { return x.enabled; }).map(function (x) { return x.from; });
    var step = {
      seq: Number(n.seq), type: n.type, name: n.name,
      config: cfg, depends_on: depends, enabled: n.enabled === false ? 0 : 1
    };
    if (isContainer(n)) { cfg.body = childrenOf(n.id).map(stepForNode); }
    // 旧 ROWS 循环体里的 script 步骤使用顶层 code，导出时保留以兼容旧执行路径
    if (n.parent && n.type === 'script' && Object.prototype.hasOwnProperty.call(n.config || {}, 'code')) {
      step.code = n.config.code;
    }
    return step;
  }

  function exportSteps() {
    return nodes.filter(function (n) { return !n.parent; })
      .sort(function (a, b) { return Number(a.seq) - Number(b.seq); })
      .map(stepForNode);
  }

  function loadSteps(steps) {
    nodes = []; edges = []; seqCounter = 1;
    selectedNode = null; selectedEdge = null; linkSource = null; hoverContainer = null;
    linkMode = null; linking = null; showLinkMgr = false;
    var usedSeq = {}, seqMap = {}, pending = [];
    function alloc(raw) {
      var r = Number(raw) || 0;
      if (r > 0 && !usedSeq[r]) { usedSeq[r] = 1; seqMap[r] = r; return r; }
      var s = seqCounter++;
      while (usedSeq[s]) { s = seqCounter++; }
      usedSeq[s] = 1;
      if (r > 0 && seqMap[r] === undefined) { seqMap[r] = s; }
      return s;
    }
    function loadList(list, parentId) {
      if (!Array.isArray(list)) return;
      list.forEach(function (s, i) {
        if (!s || typeof s !== 'object') return;
        var loop = s.type === 'loop';
        var cfg = clone(s.config && typeof s.config === 'object' ? s.config : {});
        var ui = cfg._ui && typeof cfg._ui === 'object' ? cfg._ui : {};
        delete cfg._ui;
        var body = loop && Array.isArray(cfg.body) ? cfg.body : [];
        if (loop) { delete cfg.body; }
        if (!Object.prototype.hasOwnProperty.call(cfg, 'code') && s.code !== undefined) { cfg.code = s.code; }
        var seq = alloc(s.seq), meta = typeMeta(s.type), container = loop;
        var n = {
          id: uid('n'), seq: seq, type: s.type || meta.type, name: s.name || meta.name,
          enabled: s.enabled !== 0 && s.enabled !== false,
          parent: parentId || null, config: cfg,
          ui: {
            x: Number.isFinite(Number(ui.x)) ? Number(ui.x) : (20 + (i % 3) * 170),
            y: Number.isFinite(Number(ui.y)) ? Number(ui.y) : ((container ? CONTAINER_HEADER + 18 : 54) + Math.floor(i / 3) * 85),
            w: container ? Math.max(CONTAINER_MIN_W, Number(ui.w) || CONTAINER_W) : 0,
            h: container ? Math.max(CONTAINER_MIN_H, Number(ui.h) || CONTAINER_H) : 0,
            icon: ui.icon || meta.icon, color: ui.color || meta.color
          }
        };
        nodes.push(n);
        if (Array.isArray(ui.edges)) {
          ui.edges.forEach(function (e) { pending.push({ from: e.from, to: seq, e: e }); });
        } else {
          (Array.isArray(s.depends_on) ? s.depends_on : []).forEach(function (d) {
            pending.push({ from: d, to: seq, e: { enabled: true } });
          });
        }
        loadList(body, n.id);
      });
    }
    loadList(steps, null);
    pending.forEach(function (p) {
      var fromSeq = seqMap[Number(p.from)] || Number(p.from);
      var from = nodeBySeq(fromSeq), to = nodeBySeq(p.to);
      if (!from || !to || from.id === to.id) return;
      if (edges.some(function (x) { return x.from === from.id && x.to === to.id; })) return;
      edges.push({ id: uid('e'), from: from.id, to: to.id, label: p.e.label || '',
                   enabled: p.e.enabled !== false, condition: p.e.condition || 'ON_SUCCESS' });
    });
    render();
    status('已载入 ' + nodes.length + ' 个节点 / ' + edges.length + ' 条连线');
  }

  function autoLayout() {
    // 2026-11-24：按作用域分层布局——每个循环体内部独立排布，容器尺寸自动扩到容纳子节点
    function layoutScope(parentId) {
      var scope = nodes.filter(function (n) { return (n.parent || '') === (parentId || ''); });
      scope.forEach(function (n) { if (isContainer(n)) { layoutScope(n.id); } });
      var ids = {}; scope.forEach(function (n) { ids[n.id] = 1; });
      var depth = {}, indeg = {}, adj = {};
      scope.forEach(function (n) { depth[n.id] = 0; indeg[n.id] = 0; });
      edges.forEach(function (e) {
        if (e.enabled === false || !ids[e.from] || !ids[e.to]) return;
        (adj[e.from] = adj[e.from] || []).push(e.to);
        indeg[e.to] = (indeg[e.to] || 0) + 1;
      });
      var q = scope.filter(function (n) { return !indeg[n.id]; }).map(function (n) { return n.id; });
      var seen = {};
      while (q.length) {
        var id = q.shift(); if (seen[id]) continue; seen[id] = 1;
        (adj[id] || []).forEach(function (v) {
          depth[v] = Math.max(depth[v] || 0, (depth[id] || 0) + 1);
          indeg[v]--; if (indeg[v] === 0) q.push(v);
        });
      }
      var baseX = parentId ? 12 : 80, baseY = parentId ? CONTAINER_HEADER + 16 : 60;
      var colW = parentId ? 172 : 210, rowH = 105, colCount = {};
      scope.forEach(function (n) {
        var d = depth[n.id] || 0;
        var row = colCount[d] || 0; colCount[d] = row + 1;
        n.ui.x = baseX + d * colW; n.ui.y = baseY + row * rowH;
      });
      if (parentId) {
        var p = nodeById(parentId);
        var maxX = 0, maxY = 0;
        scope.forEach(function (n) {
          var s = nodeSize(n);
          maxX = Math.max(maxX, n.ui.x + s.w); maxY = Math.max(maxY, n.ui.y + s.h);
        });
        p.ui.w = Math.max(CONTAINER_MIN_W, clamp(maxX + 20, 0, CANVAS_W));
        p.ui.h = Math.max(CONTAINER_MIN_H, clamp(maxY + 18, 0, CANVAS_H));
      }
    }
    layoutScope(null);
    render(); status('已自动布局（含循环体内子流程）');
  }

  function sample() {
    var s = [
      { seq: 1, type: 'extract', name: 'SAP 产品抽取', config: { connector: 'sap_odata', service: 'API_PRODUCT_SRV', entity: 'A_Product' } },
      { seq: 2, type: 'raw_land', name: '原始层落地', config: { source_code: 'SAP_A_PRODUCT', biz_key_field: 'Product' }, depends_on: [1] },
      { seq: 3, type: 'transform', name: '字段转换', config: { mapping_set: 'field_mappings:confirmed' }, depends_on: [2] },
      { seq: 4, type: 'dq', name: '主键非空', config: { field: 'Product', rule_type: 'not_null', severity: 'error' }, depends_on: [3] },
      { seq: 5, type: 'load', name: '落产品主数据', config: { target: 'pg:public.product_master', write_mode: 'upsert', pk: ['Product'] }, depends_on: [4] }
    ];
    loadSteps(s); autoLayout();
  }

  function loadFromTextarea() {
    var ta = $('t-steps');
    if (!ta) return;
    try { loadSteps(JSON.parse(ta.value || '[]')); }
    catch (e) { toastMsg('DAG JSON 解析失败：' + e.message); }
  }

  // F1-1c-2：只读预览（数据预览 / 参数预览共用），不触发保存或运行
  function runPreview(mode) {
    var n = selectedNode ? nodeById(selectedNode) : null;
    var isSync = mode === 'sync' && n && n.type === 'data_sync';
    var isTransform = mode === 'transform' && n && n.type === 'data_transform';
    if (!n || (n.type !== 'param_assignment' && !isSync && !isTransform)) { toastMsg('请先选中参数赋值、数据同步或数据转换节点'); return; }
    var codeEl = $('t-code'); var code = codeEl ? codeEl.value.trim() : '';
    if (!code) { toastMsg('请先填写任务 code'); return; }
    var hint = isTransform ? $('dagTransformPreviewHint') : (isSync ? $('dagSyncPreviewHint') : $('dagPreviewHint'));
    if (hint) hint.textContent = '预览中…';
    var url = isTransform ? CFG.previewTransformUrl : (isSync ? CFG.previewSyncUrl : CFG.previewParamUrl);
    // F2-6：模拟第 N 次循环——循环内数据同步按循环序号注入参数调试值
    var loopIndex = 1;
    var loopEl = isSync ? ($('dagSyncLoopIndex') || $('dagSyncSourceLoopIndex')) : null;
    if (loopEl) { loopIndex = Math.max(1, Number(loopEl.value) || 1); }
    fetch(url, {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ task_code: code, config: n.config, limit: 5, loop_index: loopIndex })
    }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { if (hint) hint.textContent = '预览失败：' + (j.error || '未知错误'); toastMsg('预览失败：' + (j.error || '')); return; }
      if (mode === 'param') {
        var applied = 0;
        (n.config.outputs || []).forEach(function (o) {
          if (o && o.param && j.previewValuesByParam && j.previewValuesByParam[o.param] != null) {
            o.debugValue = j.previewValuesByParam[o.param]; applied++;
          }
        });
        if (hint) hint.textContent = '已回填 ' + applied + ' 个参数的调试值（前5值），请检查后保存。';
        propsHtml();
      } else {
        var box = isTransform ? $('dagTransformPreviewBox') : (isSync ? $('dagSyncPreviewBox') : $('dagPreviewBox'));
        if (box) {
          var cols = j.columns || [];
          var head = '<table class="dag-out-table"><thead><tr><th>#</th>' +
            cols.map(function (c) { return '<th>' + esc(c) + '</th>'; }).join('') + '</tr></thead><tbody>';
          var body = (j.rows || []).map(function (r, i) {
            return '<tr><td>' + (i + 1) + '</td>' + cols.map(function (c) {
              return '<td>' + esc(r[c] == null ? '' : r[c]) + '</td>';
            }).join('') + '</tr>';
          }).join('');
          box.innerHTML = head + body + '</tbody></table><div class="hint">显示前 ' + (j.rows || []).length +
            ' / ' + (j.rowCount || 0) + ' 行。</div>';
        }
        if (hint) hint.textContent = '只读预览成功，共 ' + (j.rowCount || 0) + ' 行'
          + (isSync ? '（模拟第 ' + loopIndex + ' 次循环）' : '')
          + (isTransform ? '；算子 ' + (j.operators || []).length + ' 个，分支 ' + Object.keys(j.branches || {}).length + ' 个' : '') + '。';
      }
      toastMsg('预览成功');
    }).catch(function (e) { if (hint) hint.textContent = '预览异常：' + e.message; toastMsg('预览异常：' + e.message); });
  }

  /** 2026-11-24：复用只读预览端点取来源列头，回填字段映射（对应 FDL「重新获取」） */
  function refetchSyncFields(n) {
    var codeEl = $('t-code'); var code = codeEl ? codeEl.value.trim() : '';
    if (!code) { toastMsg('请先填写任务 code'); return; }
    var previewCfg = JSON.parse(JSON.stringify(n.config || {}));
    previewCfg.mapping = { mode: 'same', items: [] };
    fetch(CFG.previewSyncUrl, {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ task_code: code, config: previewCfg, limit: 1, loop_index: 1 })
    }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { toastMsg('重新获取失败：' + (j.error || '未知错误')); return; }
      var cols = j.columns || [];
      if (!cols.length) { toastMsg('来源没有可获取字段'); return; }
      var m = (n.config.mapping && typeof n.config.mapping === 'object') ? n.config.mapping : (n.config.mapping = {});
      m.items = cols.map(function (c) {
        return { source: c, target: c, sourceType: '', targetType: '', comment: '',
                 pk: false, notNull: false, partition: false };
      });
      m.mode = 'custom';
      propsHtml();
      toastMsg('已回填 ' + cols.length + ' 个字段，请核对映射');
    }).catch(function (e) { toastMsg('重新获取异常：' + e.message); });
  }

  function save() {
    var steps = exportSteps();
    if (!steps.length) { toastMsg('画布为空，没有可保存节点'); return; }
    var ta = $('t-steps');
    if (ta) ta.value = JSON.stringify(steps, null, 2);
    var g = function (id) { var el = $(id); return el ? el.value.trim() : ''; };
    var payload = {
      code: g('t-code'),
      task: { code: g('t-code'), name: g('t-name'), source_id: Number(g('t-sid')) || 0,
              trigger_type: g('t-trigger') || 'manual', cron: g('t-cron'), status: g('t-status') || 'draft' },
      steps: steps
    };
    if (!payload.task.code) { toastMsg('请先填写任务 code'); return; }
    // F1-3：画布保存走草稿态，发布后才进入生产态（FDL 双模式）
    withExtra(payload);
    fetch(CFG.draftSaveUrl, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        toastMsg(j.ok ? '草稿已保存（发布后生效）' : ('保存失败：' + (j.error || '')));
        if (j.ok && typeof window.loadTasks === 'function') window.loadTasks();
      })
      .catch(function (e) { toastMsg('保存异常：' + e.message); });
  }

  /** FDL 式发布入口：先确保草稿落库，再发布成调度任务 */
  function publish() {
    var g = function (id) { var el = $(id); return el ? el.value.trim() : ''; };
    var code = g('t-code');
    if (!code) { toastMsg('请先填写任务 code 并保存画布'); return; }
    var payload = {
      code: code,
      task: { code: code, name: g('t-name'), source_id: Number(g('t-sid')) || 0,
              trigger_type: g('t-trigger') || 'manual', cron: g('t-cron'), status: g('t-status') || 'draft' },
      steps: exportSteps()
    };
    if (!payload.steps.length) { toastMsg('画布为空，不能发布'); return; }
    withExtra(payload);
    var pubPayload = withExtra({ code: code, operator: 'designer', note: '' });
    fetch(CFG.draftSaveUrl, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j.ok) { throw new Error(j.error || '草稿保存失败'); }
        return fetch(CFG.publishUrl, {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(pubPayload)
        });
      })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        toastMsg(j.ok ? ('已发布为调度任务 v' + (j.data && j.data.version || '?')) : ('发布失败：' + (j.error || '')));
        if (j.ok && typeof window.loadTasks === 'function') window.loadTasks();
      })
      .catch(function (e) { toastMsg('发布异常：' + e.message); });
  }

  /** FDL 式版本管理：版本列表 / 内容比对 / 一键回滚 */
  function versionPanel() {
    var el = $('t-code');
    var code = el ? el.value.trim() : '';
    if (!code) { toastMsg('请先填写任务 code'); return; }
    fetch('/api/fdl/task/versions/' + encodeURIComponent(code))
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j.ok) { toastMsg(j.error || '版本读取失败'); return; }
        var rows = (j.rows || []).map(function (v) {
          return '<tr><td>v' + esc(v.to_version) + '</td><td>' + esc(v.from_version) + '</td><td>' +
            esc(v.operator) + '</td><td>' + esc(v.created_at) + '</td><td>' + esc(v.status || 'active') +
            '</td><td>' + (v.has_snapshot ? '有' : '无') + '</td><td>' +
            '<button type="button" class="btn sm" data-ver-diff="' + v.to_version + '">比对</button> ' +
            '<button type="button" class="btn sm danger" data-ver-rollback="' + v.to_version + '">回滚</button></td></tr>';
        }).join('');
        var box = $('dagProps');
        box.innerHTML = '<div class="dag-fields"><div class="wide"><b>版本管理 · ' + esc(code) + '</b>' +
          '<table class="dag-out-table"><thead><tr><th>版本</th><th>从</th><th>操作人</th><th>时间</th><th>状态</th><th>快照</th><th>操作</th></tr></thead><tbody>' +
          rows + '</tbody></table></div><div class="wide"><div id="dagVerDiff" class="hint">点击「比对」查看与上一版的节点/连线/参数差异。</div></div></div>';
        var hint = $('dagInspectorHint'); if (hint) { hint.textContent = '版本管理'; }
        Array.prototype.forEach.call(box.querySelectorAll('[data-ver-diff]'), function (b) {
          b.onclick = function () {
            var v = Number(b.getAttribute('data-ver-diff'));
            fetch('/api/fdl/task/version/diff?code=' + encodeURIComponent(code) + '&a=' + Math.max(0, v - 1) + '&b=' + v)
              .then(function (r) { return r.json(); })
              .then(function (d) {
                var out = $('dagVerDiff'); if (!out) { return; }
                if (!d.ok) { out.textContent = '比对失败: ' + (d.error || ''); return; }
                var lines = [];
                (d.nodes || []).forEach(function (n) {
                  lines.push(n.op + ': v' + n.seq + ' ' + n.name + (n.fields ? ' [' + n.fields.join(',') + ']' : ''));
                });
                (d.edges || []).forEach(function (e) { lines.push('连线 ' + e.op + ' ' + e.from + '→' + e.to); });
                (d.params || []).forEach(function (p) { lines.push('参数 ' + p.op + ' ' + p.name); });
                out.textContent = lines.join(' | ') || '无差异';
              });
          };
        });
        Array.prototype.forEach.call(box.querySelectorAll('[data-ver-rollback]'), function (b) {
          b.onclick = function () {
            var v = Number(b.getAttribute('data-ver-rollback'));
            if (!window.confirm('回滚到 v' + v + '？将生成新版本，历史记录保留。')) { return; }
            fetch('/api/fdl/task/rollback', {
              method: 'POST', headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ code: code, version: v })
            }).then(function (r) { return r.json(); })
              .then(function (d) {
                toastMsg(d.ok ? ('已回滚，生成 v' + d.version) : ('回滚失败: ' + (d.error || '')));
                if (d.ok) { versionPanel(); }
              });
          };
        });
      })
      .catch(function (e) { toastMsg('版本异常: ' + e.message); });
  }

  // F1-1c-3：内置参数 8 项（对齐 FDL 实机「参数 / 定义 / 用法」原文，不自行改写定义）
  var BUILTIN_PARAMS = [
    ['${cyctime}', '调度配置中每次运行的时间节点，格式 yyyy-mm-dd hh:mm:ss', '直接引用'],
    ['${workname}', '当前任务名称', '直接引用'],
    ['${prepose.successInfo}', '上游所有执行成功的节点名称', '直接引用'],
    ['${prepose.failedInfo}', '上游所有执行失败的节点名称', '直接引用'],
    ['${loopTimes}', '循环容器内当前循环次数（初次 1，递增）', '直接引用'],
    ['${任务名称.opresult}', '指定任务最近一次运行结果（示例 ${任务1.opresult}）', '需选择任务'],
    ['${节点名称.opresult}', '当前任务指定节点最近一次运行结果（示例 ${数据同步.opresult}）', '需选择节点'],
    ['${任务名称.节点名称.opresult}', '指定任务（非当前）指定节点最近一次运行结果（示例 ${任务1.数据同步.opresult}）', '需选择节点+任务']
  ];

  /** F2-5：DO_WHILE 执行条件对话框（最小可用运算符集，实机未确认部分不实现） */
  var LOOP_OPS = [
    ['==', '等于'], ['!=', '不等于'], ['>', '大于'], ['>=', '大于等于'],
    ['<', '小于'], ['<=', '小于等于'], ['contains', '包含'], ['empty', '为空'], ['notEmpty', '不为空']
  ];

  function showLoopCondition(n) {
    if (!n) return;
    var cfg = n.config || {};
    var c = (cfg.conditions && typeof cfg.conditions === 'object') ? cfg.conditions : {};
    var items = (Array.isArray(c.items) ? c.items : []).map(function (it) {
      return { param: it.param || '', op: it.op || '==', value: it.value == null ? '' : String(it.value) };
    });
    if (!items.length) items.push({ param: '', op: '==', value: '' });
    var logic = c.logic === 'OR' ? 'OR' : 'AND';
    var old = document.getElementById('fdlLoopCondDialog');
    if (old && old.parentNode) old.parentNode.removeChild(old);
    var mask = document.createElement('div');
    mask.id = 'fdlLoopCondDialog';
    mask.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center;z-index:210';
    mask.innerHTML = '<div style="background:#fff;border-radius:14px;padding:20px;width:760px;max-width:94vw;max-height:84vh;overflow:auto">' +
      '<div style="display:flex;justify-content:space-between;align-items:center"><h3 style="font-size:15px;margin:0">执行条件</h3>' +
      '<button type="button" class="btn sm" data-cond-cancel="1">关闭</button></div>' +
      '<div class="hint" style="margin:10px 0">点击添加条件，设置下游节点的运行条件。条件在每轮循环体执行后判定。</div>' +
      '<div id="fdlLoopCondBody"></div>' +
      '<div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-top:10px">' +
      '<button type="button" class="btn sm" data-cond-add="1">添加条件（且）</button>' +
      '<button type="button" class="btn sm" data-cond-logic="1" id="fdlCondLogic">切换为「或」</button>' +
      '<button type="button" class="btn sm danger" data-cond-clear="1">清空</button></div>' +
      '<div style="display:flex;justify-content:flex-end;gap:6px;margin-top:16px">' +
      '<button type="button" class="btn sm" data-cond-cancel="1">取消</button>' +
      '<button type="button" class="btn sm primary" data-cond-ok="1">确定</button></div></div>';
    document.body.appendChild(mask);
    var body = document.getElementById('fdlLoopCondBody');

    function paramOptions(sel, i) {
      var ap = assignedParams();
      var groups = '<optgroup label="任务参数 / 赋值参数">' + ap.map(function (a) {
        return '<option value="${' + esc(a.name) + '}"' + (sel === '${' + a.name + '}' ? ' selected' : '') +
          '>${' + esc(a.name) + '} · ' + esc(a.node) + '</option>';
      }).join('') + '</optgroup>';
      var bi = '<optgroup label="内置参数">' + BUILTIN_PARAMS.map(function (p) {
        return '<option value="' + esc(p[0]) + '"' + (sel === p[0] ? ' selected' : '') + '>' + esc(p[0]) + '</option>';
      }).join('') + '</optgroup>';
      return '<select data-cond-field="param" data-idx="' + i + '">' + (ap.length || bi ? groups + bi : '<option value="">（无可用参数）</option>') + '</select>';
    }
    function render() {
      body.innerHTML = '<table class="dag-out-table"><thead><tr><th>参数</th><th>运算符</th><th>比较值</th><th></th></tr></thead><tbody>' +
        items.map(function (it, i) {
          return '<tr><td>' + paramOptions(it.param, i) + '</td>' +
            '<td><select data-cond-field="op" data-idx="' + i + '">' + LOOP_OPS.map(function (o) {
              return '<option value="' + o[0] + '"' + (it.op === o[0] ? ' selected' : '') + '>' + o[1] + '</option>';
            }).join('') + '</select></td>' +
            '<td><input data-cond-field="value" data-idx="' + i + '" value="' + esc(it.value) + '" placeholder="支持 ${参数}"></td>' +
            '<td><button type="button" class="btn sm danger" data-cond-del="' + i + '">删</button></td></tr>';
        }).join('') + '</tbody></table>';
      body.querySelectorAll('[data-cond-field]').forEach(function (el) {
        el.addEventListener('input', function () {
          var i = Number(el.getAttribute('data-idx'));
          if (items[i]) { items[i][el.getAttribute('data-cond-field')] = el.value; }
        });
        el.addEventListener('change', function () {
          var i = Number(el.getAttribute('data-idx'));
          if (items[i]) { items[i][el.getAttribute('data-cond-field')] = el.value; }
        });
      });
      var lt = document.getElementById('fdlCondLogic');
      if (lt) { lt.textContent = logic === 'OR' ? '当前：或（点击切换为且）' : '当前：且（点击切换为或）'; }
    }
    render();
    mask.addEventListener('input', function () { /* 行内已绑定 */ });
    mask.addEventListener('click', function (e) {
      var b = e.target.closest('button');
      if (!b) { if (e.target === mask) document.body.removeChild(mask); return; }
      if (b.getAttribute('data-cond-cancel')) { document.body.removeChild(mask); return; }
      if (b.getAttribute('data-cond-add')) {
        items.push({ param: '', op: '==', value: '' }); render(); return;
      }
      if (b.getAttribute('data-cond-logic')) { logic = logic === 'OR' ? 'AND' : 'OR'; render(); return; }
      if (b.getAttribute('data-cond-clear')) { items = []; render(); return; }
      var del = b.getAttribute('data-cond-del');
      if (del !== null && del !== undefined) { items.splice(Number(del), 1); render(); return; }
      if (b.getAttribute('data-cond-ok')) {
        n.config.conditions = { logic: logic, items: items.filter(function (it) { return !!it.param; }) };
        document.body.removeChild(mask); propsHtml(); return;
      }
    });
  }

  /** F1-1c-3 参数列表三分页：任务参数（静态/赋值）/ 全局参数 / 内置参数 */
  function showParams() {
    var el = $('t-code');
    var code = el ? el.value.trim() : '';
    if (!code) { toastMsg('请先填写任务 code'); return; }
    var old = document.getElementById('fdlParamDialog');
    if (old && old.parentNode) old.parentNode.removeChild(old);
    var mask = document.createElement('div');
    mask.id = 'fdlParamDialog';
    mask.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center;z-index:200';
    mask.innerHTML = '<div style="background:#fff;border-radius:14px;padding:20px;width:720px;max-width:94vw;max-height:84vh;overflow:auto">' +
      '<div style="display:flex;justify-content:space-between;align-items:center"><h3 style="font-size:15px;margin:0">参数列表 · ' + esc(code) + '</h3>' +
      '<button type="button" class="btn sm" data-pclose="1">关闭</button></div>' +
      '<div style="display:flex;gap:6px;margin:14px 0 10px;border-bottom:1px solid #e5e7eb">' +
      ['任务参数', '全局参数', '内置参数'].map(function (t, i) {
        return '<button type="button" class="btn sm" data-ptab="' + t + '" style="border:none;border-bottom:2px solid ' +
          (i === 0 ? '#2563eb' : 'transparent') + ';background:none;border-radius:0">' + t + '</button>';
      }).join('') + '</div><div id="fdlParamBody"></div></div>';
    document.body.appendChild(mask);
    var body = document.getElementById('fdlParamBody');

    function staticTable(rows) {
      var tr = (rows || []).map(function (p) {
        return '<tr><td>' + esc(p.name) + '</td><td>' + esc(p.type || 'string') + '</td><td>' +
          esc(p.type === 'secret' ? '***' : p.value) + '</td></tr>';
      }).join('');
      return '<div class="hint" style="margin:6px 0">静态参数（任务参数表）</div>' +
        '<table class="dag-out-table"><thead><tr><th>参数名</th><th>参数类型</th><th>参数值</th></tr></thead><tbody>' +
        (tr || '<tr><td colspan="3">（无）</td></tr>') + '</tbody></table>';
    }
    function assignedTable() {
      var rows = [];
      nodes.forEach(function (n) {
        if (!n || !n.config) return;
        (n.config.outputs || []).forEach(function (o) {
          if (!o || !o.param) return;
          rows.push([o.param, n.name || n.type, o.debugValue || o.default || '']);
        });
      });
      var tr = rows.map(function (r) {
        return '<tr><td>' + esc(r[0]) + '</td><td>' + esc(r[1]) + '</td><td>' + esc(r[2]) + '</td></tr>';
      }).join('');
      return '<div class="hint" style="margin:10px 0 6px">赋值参数（来自节点输出）</div>' +
        '<table class="dag-out-table"><thead><tr><th>参数名</th><th>来源节点</th><th>调试值</th></tr></thead><tbody>' +
        (tr || '<tr><td colspan="3">（无）</td></tr>') + '</tbody></table>';
    }
    function builtinTable() {
      var tr = BUILTIN_PARAMS.map(function (p) {
        return '<tr><td><code>' + esc(p[0]) + '</code></td><td>' + esc(p[1]) + '</td><td>' + esc(p[2]) + '</td></tr>';
      }).join('');
      return '<table class="dag-out-table"><thead><tr><th>参数</th><th>定义</th><th>用法</th></tr></thead><tbody>' + tr + '</tbody></table>';
    }
    function renderTab(tab) {
      body.innerHTML = '';
      if (tab === '任务参数') {
        fetch('/api/fdl/task/params/' + encodeURIComponent(code))
          .then(function (r) { return r.json(); })
          .then(function (j) {
            if (!j.ok) { body.textContent = '参数读取失败：' + (j.error || ''); return; }
            body.innerHTML = staticTable(j.rows || []) + assignedTable() +
              '<div style="margin-top:14px;display:flex;gap:6px;align-items:center;flex-wrap:wrap">' +
              '<input id="fdlNewParam" placeholder="参数名" style="width:140px;padding:6px;border:1px solid #d1d5db;border-radius:6px">' +
              '<input id="fdlNewValue" placeholder="参数值" style="width:180px;padding:6px;border:1px solid #d1d5db;border-radius:6px">' +
              '<select id="fdlNewType" style="padding:6px;border:1px solid #d1d5db;border-radius:6px">' +
              ['string', 'number', 'date', 'secret'].map(function (t) { return '<option>' + t + '</option>'; }).join('') +
              '</select><button type="button" class="btn sm" data-padd="1">新增静态参数</button></div>';
          })
          .catch(function (e) { body.textContent = '参数异常：' + e.message; });
      } else if (tab === '全局参数') {
        body.innerHTML = '<div class="hint">全局参数源尚未接入，暂不展示占位数据（避免编造）。</div>';
      } else {
        body.innerHTML = builtinTable();
      }
      mask.querySelectorAll('[data-ptab]').forEach(function (b) {
        b.style.borderBottomColor = b.getAttribute('data-ptab') === tab ? '#2563eb' : 'transparent';
      });
    }
    mask.addEventListener('click', function (e) {
      var b = e.target.closest('button');
      if (!b) return;
      if (b.getAttribute('data-pclose')) { document.body.removeChild(mask); return; }
      if (e.target === mask) { document.body.removeChild(mask); return; }
      var tab = b.getAttribute('data-ptab');
      if (tab) { renderTab(tab); return; }
      if (b.getAttribute('data-padd')) {
        var g = function (id) { var x = $(id); return x ? x.value.trim() : ''; };
        var name = g('fdlNewParam');
        if (!name) { toastMsg('请填写参数名'); return; }
        fetch('/api/fdl/task/param/save', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ code: code, name: name, value: g('fdlNewValue'), type: g('fdlNewType') || 'string', description: '' })
        }).then(function (r) { return r.json(); })
          .then(function (k) { toastMsg(k.ok ? '参数已保存' : ('失败：' + (k.error || ''))); renderTab('任务参数'); });
      }
    });
    renderTab('任务参数');
  }

  function bind() {
    renderPalette();
    var box = $('dagPalette');
    if (box) {
      box.addEventListener('click', function (e) {
        var b = e.target.closest('button[data-type]');
        if (b) { addNode(b.getAttribute('data-type')); status('已添加 ' + b.getAttribute('data-type')); }
      });
      // 2026-11-24：组件面板 HTML5 拖拽——拖到画布空白处或循环容器框内
      box.addEventListener('dragstart', function (e) {
        var b = e.target.closest('button[data-type]');
        if (!b || !e.dataTransfer) return;
        try {
          e.dataTransfer.setData('text/plain', 'dagtype:' + b.getAttribute('data-type'));
          e.dataTransfer.effectAllowed = 'copy';
        } catch (ignore) {}
      });
    }

    var canvas = $('dagCanvas');
    if (canvas) {
      canvas.addEventListener('dragover', function (e) {
        if (!e.dataTransfer) return;
        e.preventDefault(); e.dataTransfer.dropEffect = 'copy';
        var pt = canvasPoint(e), c = containerAt(pt.x, pt.y, null);
        if ((c ? c.id : '') !== hoverContainer) { hoverContainer = c ? c.id : null; highlightContainer(c); }
      });
      canvas.addEventListener('dragleave', function () { hoverContainer = null; highlightContainer(null); });
      canvas.addEventListener('drop', function (e) {
        var txt = e.dataTransfer ? (e.dataTransfer.getData('text/plain') || '') : '';
        var m = /^dagtype:([a-z_]+)$/i.exec(String(txt).trim());
        if (!m) return;
        e.preventDefault();
        var pt = canvasPoint(e), c = containerAt(pt.x, pt.y, null);
        var container = isContainer({ type: m[1] });
        var w = container ? CONTAINER_W : NODE_W, h = container ? CONTAINER_H : NODE_H;
        var o = c ? { x: absPos(c).x, y: absPos(c).y + CONTAINER_HEADER } : { x: 0, y: 0 };
        var n = addNode(m[1], pt.x - w / 2 - o.x, pt.y - h / 2 - o.y, null, null, null, c ? c.id : null);
        hoverContainer = null; highlightContainer(null);
        if (n) status('已拖入' + (c ? '循环体「' + c.name + '」' : '画布') + '：' + n.name);
      });
    }

    var layer = $('dagNodes');
    if (layer) {
      var lastTransformClick = null;
      layer.addEventListener('mousedown', function (e) {
        var port = e.target.closest('.port');
        var el = e.target.closest('.dag-node');
        if (!el) return;
        var id = el.getAttribute('data-id');
        // 双击入口不能依赖原生 dblclick：单击处理器会 render() 整体替换节点 DOM，
        // 两次 click 落在不同元素上，浏览器常不派发 dblclick。故在 mousedown 阶段拦截。
        if (!port && e.target.closest && e.target.closest('[data-dt-open]')) {
          dragging = null; selectedNode = id; selectedEdge = null;
          openSubCanvas(id); e.preventDefault(); e.stopPropagation(); return;
        }
        if (!port && Number(e.detail) >= 2) {
          var dn = nodeById(id);
          if (dn && dn.type === 'data_transform') {
            dragging = null; lastTransformClick = null;
            selectedNode = id; selectedEdge = null;
            openSubCanvas(id); e.preventDefault(); e.stopPropagation(); return;
          }
        }
        if (port) {
          // 不重绘节点 DOM：否则 mouseup/click 落在被替换的元素上，点选连线会失效
          var dir = (port.classList && port.classList.contains('in')) ? 'in' : 'out';
          var p0 = canvasPoint(e);
          linking = { dir: dir, anchor: id, sx: p0.x, sy: p0.y, pt: p0, moved: false, target: null, valid: null };
          linkMode = null; linkSource = null; showLinkMgr = false;
          selectedNode = id; selectedEdge = null;
          if (el.classList) el.classList.add('link-source');
          propsHtml(); renderEdges();
          status(dir === 'out' ? '拖到下游节点松手即连线；单击进入点选模式（Esc 取消）'
                               : '拖到上游节点松手即连线；单击进入点选模式（Esc 取消）');
          e.preventDefault(); e.stopPropagation(); return;
        }
        var n = nodeById(id); if (!n) return;
        var pt = canvasPoint(e), a = absPos(n);
        if (e.target.closest('[data-resize]') && isContainer(n)) {
          dragging = { kind: 'resize', id: id, sx: pt.x, sy: pt.y, sw: n.ui.w, sh: n.ui.h, el: el };
        } else {
          dragging = { kind: 'move', id: id, dx: pt.x - a.x, dy: pt.y - a.y, el: el };
        }
        selectedNode = id; selectedEdge = null;
        linkMode = null; linkSource = null; showLinkMgr = false;
        propsHtml();
        e.preventDefault();
      });
      layer.addEventListener('dblclick', function (e) {
        var el = e.target.closest('.dag-node'); if (!el) { return; }
        var n = nodeById(el.getAttribute('data-id'));
        if (n && n.type === 'data_transform') { openSubCanvas(n.id); e.preventDefault(); }
      });
      layer.addEventListener('click', function (e) {
        var el = e.target.closest('.dag-node'); if (!el) return;
        var id = el.getAttribute('data-id');
        if (linkMode) {
          if (id !== linkMode.id) {
            var f = linkMode.dir === 'in' ? id : linkMode.id;
            var t = linkMode.dir === 'in' ? linkMode.id : id;
            addEdge(f, t);
          }
          linkMode = null; linkSource = null; render(); return;
        }
        if (linkSource && linkSource !== id) { addEdge(linkSource, id); linkSource = null; render(); }
        else {
          // 兜底：部分浏览器在 DOM 被重建后不派发 dblclick，这里用时间窗识别连续两次单击
          var cn = nodeById(id);
          if (cn && cn.type === 'data_transform') {
            var now = Date.now();
            if (lastTransformClick && lastTransformClick.id === id && now - lastTransformClick.t < 600) {
              lastTransformClick = null; openSubCanvas(id); e.preventDefault(); return;
            }
            lastTransformClick = { id: id, t: now };
          } else { lastTransformClick = null; }
          selectedNode = id; selectedEdge = null; showLinkMgr = false; render();
        }
      });
    }

    var svg = $('dagEdges');
    if (svg) svg.addEventListener('click', function (e) {
      var p = e.target.closest('[data-id]'); if (!p) return;
      selectedEdge = p.getAttribute('data-id'); selectedNode = null;
      linkSource = null; linkMode = null; showLinkMgr = false;
      render(); e.stopPropagation();
    });

    window.addEventListener('mousemove', function (e) {
      if (linking) {
        var lp = canvasPoint(e);
        linking.pt = lp;
        if (Math.abs(lp.x - linking.sx) + Math.abs(lp.y - linking.sy) > 6) linking.moved = true;
        var cand = nodeAtPoint(lp.x, lp.y, linking.anchor);
        linking.target = cand ? cand.id : null;
        var lf = linking.dir === 'out' ? linking.anchor : (cand ? cand.id : null);
        var lt = linking.dir === 'out' ? (cand ? cand.id : null) : linking.anchor;
        linking.valid = cand ? canLink(lf, lt) : null;
        setLinkHover(cand, !!(linking.valid && linking.valid.ok));
        renderEdges();
        status(!cand ? '拖到目标节点松手即连线'
          : (linking.valid.ok ? '松手连接到「' + cand.name + '」' : linking.valid.msg));
        e.preventDefault(); return;
      }
      if (!dragging) return;
      var n = nodeById(dragging.id); if (!n) return;
      var pt = canvasPoint(e);
      if (dragging.kind === 'resize') {
        n.ui.w = clamp(dragging.sw + pt.x - dragging.sx, CONTAINER_MIN_W, CANVAS_W);
        n.ui.h = clamp(dragging.sh + pt.y - dragging.sy, CONTAINER_MIN_H, CANVAS_H);
        dragging.el.style.width = n.ui.w + 'px'; dragging.el.style.height = n.ui.h + 'px';
        childrenOf(n.id).forEach(function (c) {
          var s = nodeSize(c);
          c.ui.x = clamp(c.ui.x, 6, Math.max(6, n.ui.w - s.w - 6));
          c.ui.y = clamp(c.ui.y, 6, Math.max(6, n.ui.h - s.h - 6));
        });
      } else {
        // 拖动中允许越过容器边界（视觉上可拖出），松手时按落点重挂并回弹到目标容器内
        var o = parentOffset(n), s = nodeSize(n);
        n.ui.x = clamp(pt.x - dragging.dx - o.x, -o.x, CANVAS_W - s.w - o.x);
        n.ui.y = clamp(pt.y - dragging.dy - o.y, -o.y, CANVAS_H - s.h - o.y);
        var a = absPos(n);
        dragging.el.style.left = a.x + 'px'; dragging.el.style.top = a.y + 'px';
        var c = containerAt(pt.x, pt.y, n.id);
        if ((c ? c.id : '') !== hoverContainer) { hoverContainer = c ? c.id : null; highlightContainer(c); }
      }
      renderEdges();
    });
    window.addEventListener('mouseup', function (e) {
      if (linking) {
        var lk = linking;
        linking = null; clearLinkHover();
        if (lk.moved && lk.target) {
          var mf = lk.dir === 'out' ? lk.anchor : lk.target;
          var mt = lk.dir === 'out' ? lk.target : lk.anchor;
          linkMode = null; linkSource = null;
          addEdge(mf, mt); // 内部 render()，含失败提示
        } else if (!lk.moved) {
          // 纯单击：进入点选模式，保留节点 DOM 以便后续 click 正常冒泡
          linkMode = { id: lk.anchor, dir: lk.dir };
          linkSource = lk.anchor;
          propsHtml(); renderEdges();
          status('点选模式：点击' + (lk.dir === 'out' ? '下游' : '上游') + '节点完成连线，Esc 取消');
        }
        e.preventDefault(); return;
      }
      if (!dragging) return;
      var d = dragging; dragging = null; hoverContainer = null; highlightContainer(null);
      if (d.kind === 'move') {
        var n = nodeById(d.id);
        if (n) {
          var pt = canvasPoint(e), targetC = containerAt(pt.x, pt.y, n.id);
          var moved = reparent(n, targetC);
          if (!moved) {
            var p = n.parent ? nodeById(n.parent) : null, s2 = nodeSize(n);
            if (p) {
              n.ui.x = clamp(n.ui.x, 6, Math.max(6, p.ui.w - s2.w - 6));
              n.ui.y = clamp(n.ui.y, 6, Math.max(6, p.ui.h - s2.h - 6));
            }
          }
        }
      }
      render(); propsHtml();
    });

    var props = $('dagProps');
    if (props) props.addEventListener('input', function (e) {
      var t = e.target, act = t.getAttribute && t.getAttribute('data-act');
      var n = selectedNode ? nodeById(selectedNode) : null;
      if (act === 'sql-connection' && n && n.type === 'sql_script') {
        n.config.connection = t.value;
        propsHtml();
        var picked = sqlSourceByCode(t.value);
        status(picked ? ('已选择数据源：' + picked.name + '（' + picked.code + '）') : '已设置数据连接：' + t.value);
        return;
      }
      var eid = t.getAttribute && t.getAttribute('data-edge-label');
      if (eid) { var e2 = edgeById(eid); if (e2) { e2.label = t.value; renderEdges(); } return; }
      // 连线管理：输入即生效，跨容器/成环即时拒绝并回滚下拉框
      var lmAct = t.getAttribute && t.getAttribute('data-act');
      var lmEdgeId = t.getAttribute && t.getAttribute('data-edge');
      if (lmEdgeId && (lmAct === 'lm-label' || lmAct === 'lm-condition' || lmAct === 'lm-enabled')) {
        var lmE = edgeById(lmEdgeId);
        if (lmE) {
          if (lmAct === 'lm-label') lmE.label = t.value;
          if (lmAct === 'lm-condition') lmE.condition = t.value;
          if (lmAct === 'lm-enabled') lmE.enabled = !!t.checked;
          renderEdges();
        }
        return;
      }
      if (lmAct === 'lm-edit' && lmEdgeId) {
        var lmE2 = edgeById(lmEdgeId);
        if (!lmE2) return;
        var f2 = t.getAttribute('data-field') === 'from' ? t.value : lmE2.from;
        var t2 = t.getAttribute('data-field') === 'to' ? t.value : lmE2.to;
        var chk2 = canLink(f2, t2, lmE2.id);
        if (!chk2.ok) { toastMsg(chk2.msg); propsHtml(); return; }
        lmE2.from = f2; lmE2.to = t2;
        renderEdges(); status('连线已改接：' + (nodeById(f2) || {}).name + ' → ' + (nodeById(t2) || {}).name);
        return;
      }
      if (t.getAttribute && t.getAttribute('data-cfg-channels') && n) {
        n.config.channels = String(t.value).split(',').map(function (x) { return x.trim(); }).filter(Boolean);
        return;
      }
      var loopParam = t.getAttribute && t.getAttribute('data-loop-param');
      if (loopParam && n && t.type === 'checkbox') {
        var srcCfg = (n.config.source && typeof n.config.source === 'object') ? n.config.source : (n.config.source = {});
        var arr = Array.isArray(srcCfg.params) ? srcCfg.params : (srcCfg.params = []);
        for (var q = arr.length - 1; q >= 0; q--) { if (arr[q] && arr[q].name === loopParam) { arr.splice(q, 1); } }
        if (t.checked) { arr.push({ name: loopParam, node: t.getAttribute('data-loop-node') || '' }); }
        if (arr.length) { n.config.param = arr[0].name; } else { delete n.config.param; }
        return;
      }
      var cfgKey = t.getAttribute && t.getAttribute('data-cfg');
      if (cfgKey && n && t.type !== 'checkbox' && t.tagName !== 'SELECT') {
        var parsed = (t.type === 'number') ? Number(t.value) : t.value;
        // JSON 字段实时解析为对象/数组，保证连接器收到的是结构化配置而非字符串
        if (t.getAttribute('data-json') === '1') {
          try { parsed = JSON.parse(t.value); } catch (err) { /* 输入中允许暂时非法，保留原串 */ }
        }
        setCfg(n.config, cfgKey, parsed);
        return;
      }
      // F2-6-J：API 请求 Params 表格输入
      var syncParamKey = t.getAttribute && t.getAttribute('data-sync-param');
      if (syncParamKey && n) {
        var spi = Number(t.getAttribute('data-idx'));
        var spCfg = (n.config.source && typeof n.config.source === 'object') ? n.config.source : (n.config.source = {});
        if (!Array.isArray(spCfg.params)) { spCfg.params = []; }
        if (spCfg.params[spi]) { spCfg.params[spi][syncParamKey] = t.value; }
        return;
      }
      // F2-6：字段映射表输入（含 pk/notNull/partition 复选）
      var mapKey = t.getAttribute && t.getAttribute('data-map');
      if (mapKey && n) {
        var mi = Number(t.getAttribute('data-idx'));
        var mg = (n.config.mapping && typeof n.config.mapping === 'object') ? n.config.mapping : (n.config.mapping = {});
        if (!Array.isArray(mg.items)) { mg.items = []; }
        var mit = mg.items[mi];
        if (mit) { mit[mapKey] = (t.type === 'checkbox') ? !!t.checked : t.value; }
        return;
      }
      var outKey = t.getAttribute && t.getAttribute('data-out');
      var ruleKey = t.getAttribute && t.getAttribute('data-rule');
      if ((outKey || ruleKey) && n) {
        var idx = Number(t.getAttribute('data-idx'));
        var arrKey = outKey ? 'outputs' : 'rules';
        if (!Array.isArray(n.config[arrKey])) { n.config[arrKey] = []; }
        var item = n.config[arrKey][idx];
        if (item) {
          // 复选框（闭包符）写入布尔值，非 "on" 字符串
          item[outKey || ruleKey] = (t.type === 'checkbox') ? !!t.checked : t.value;
          // F1-1c-1：列名同时写入 v2 valueSource.column，保持旧字段兼容
          if (outKey === 'field') {
            if (!item.valueSource || typeof item.valueSource !== 'object') { item.valueSource = {}; }
            item.valueSource.mode = 'column';
            item.valueSource.column = t.value;
          }
          // 旧配置切换行范围时确保 v2 结构存在
          if (outKey === 'rowScope' && (!item.valueSource || typeof item.valueSource !== 'object')) {
            item.valueSource = { mode: 'column', column: item.field || '', };
          }
        }
        return;
      }
      // 2026-11-24 数据转换：算子 / 分支 / 输出的行内编辑
      var opStruct = t.getAttribute && t.getAttribute('data-op-struct');
      if (opStruct != null && n && Array.isArray(n.config.operators)) {
        var soi = Number(opStruct);
        var skey = t.getAttribute('data-op-key');
        var skind = t.getAttribute('data-op-kind');
        var sop = n.config.operators[soi];
        if (sop && skey) {
          if (!sop.config || typeof sop.config !== 'object') sop.config = {};
          var sv = skind === 'bool' ? !!t.checked : t.value;
          if (skind === 'json') { try { sv = JSON.parse(t.value); } catch (err) { /* 保留字符串，运行期 fail loud */ } }
          // 值替换等嵌套配置：data-op-key 支持 fieldRules[0].fields / inline 等路径
          var pathMatch = /^([A-Za-z_][\w]*)\[(\d+)\]\.(.+)$/.exec(skey);
          if (pathMatch) {
            var arrKey = pathMatch[1], ai = Number(pathMatch[2]), leaf = pathMatch[3];
            if (!Array.isArray(sop.config[arrKey])) sop.config[arrKey] = [];
            while (sop.config[arrKey].length <= ai) { sop.config[arrKey].push({}); }
            if (!sop.config[arrKey][ai] || typeof sop.config[arrKey][ai] !== 'object') { sop.config[arrKey][ai] = {}; }
            sop.config[arrKey][ai][leaf] = (leaf === 'fields' || leaf === 'input') && typeof sv === 'string' && sv.indexOf(',') > 0
              ? sv.split(',').map(function (x) { return x.trim(); }).filter(Boolean) : sv;
          } else {
            sop.config[skey] = sv;
          }
          if (skey === 'input' && String(sv).indexOf(',') > 0) {
            sop.config.input = String(sv).split(',').map(function (x) { return x.trim(); }).filter(Boolean);
          }
        }
        return;
      }
      var opName = t.getAttribute && t.getAttribute('data-op-name');
      var opCfg = t.getAttribute && t.getAttribute('data-op-cfg');
      var opEnabled = t.getAttribute && t.getAttribute('data-op-enabled');
      if ((opName || opCfg || opEnabled) && n && Array.isArray(n.config.operators)) {
        var oi = Number(opEnabled != null ? opEnabled : (opName != null ? opName : opCfg));
        var op = n.config.operators[oi];
        if (op) {
          if (opName != null) op.name = t.value;
          if (opEnabled != null) op.enabled = !!t.checked;
          if (opCfg != null) { try { op.config = JSON.parse(t.value); } catch (err) { op.config = t.value; } }
        }
        return;
      }
      var brKey = null;
      ['data-br-name', 'data-br-columns', 'data-br-output', 'data-br-cfg'].forEach(function (a) {
        if (t.getAttribute && t.getAttribute(a) != null) brKey = [a, t.getAttribute(a)];
      });
      if (brKey && n && Array.isArray((n.config.distribution || {}).branches)) {
        var bi = Number(brKey[1]); var br = n.config.distribution.branches[bi];
        if (br) {
          if (brKey[0] === 'data-br-name') br.name = t.value;
          else if (brKey[0] === 'data-br-columns') br.columns = t.value.split(',').map(function (x) { return x.trim(); }).filter(Boolean);
          else if (brKey[0] === 'data-br-output') br.output = t.value;
          else { try { br.conditions = JSON.parse(t.value); } catch (err) { br.conditions = t.value; } }
        }
        return;
      }
      var outTKey = null;
      ['data-out-name', 'data-out-branch', 'data-out-cfg'].forEach(function (a) {
        if (t.getAttribute && t.getAttribute(a) != null) outTKey = [a, t.getAttribute(a)];
      });
      if (outTKey && n && Array.isArray(n.config.outputs)) {
        var ti = Number(outTKey[1]); var to = n.config.outputs[ti];
        if (to) {
          if (outTKey[0] === 'data-out-name') to.name = t.value;
          else if (outTKey[0] === 'data-out-branch') to.branch = t.value;
          else { try { to.config = JSON.parse(t.value); } catch (err) { to.config = t.value; } }
        }
        return;
      }
      if (!act) return;
      if (act === 'node-name' && n) { n.name = t.value; renderCanvasOnly(); }
      else if (act === 'node-seq' && n) { n.seq = Math.max(1, Number(t.value) || 1); renderCanvasOnly(); }
      else if (act === 'node-config' && n) { try { n.config = JSON.parse(t.value || '{}'); } catch (err) { /* 输入中允许暂时非法 */ } }
      else if (act === 'edge-label' && selectedEdge) { var e3 = edgeById(selectedEdge); if (e3) { e3.label = t.value; renderEdges(); } }
    });
    if (props) props.addEventListener('change', function (e) {
      var t = e.target, act = t.getAttribute && t.getAttribute('data-act');
      var n = selectedNode ? nodeById(selectedNode) : null;
      var cfgKey = t.getAttribute && t.getAttribute('data-cfg');
      if (cfgKey && n) {
        if (t.type === 'checkbox') { setCfg(n.config, cfgKey, t.checked); }
        else if (t.tagName === 'SELECT') { setCfg(n.config, cfgKey, t.value); }
        // F2-6-J：来源类型 / 数据集类型切换后，按实机差异重绘本页配置项
        if ((cfgKey === 'source.kind' || cfgKey === 'source.datasetType') && n.type === 'data_sync') { propsHtml(); }
        if (cfgKey === 'write.writeMode') { syncWriteToggle(); }
        return;
      }
      var opTypeIdx = t.getAttribute && t.getAttribute('data-op-type');
      if (opTypeIdx != null && n && Array.isArray(n.config.operators)) {
        var opi = Number(opTypeIdx); var opiObj = n.config.operators[opi];
        if (opiObj) {
          opiObj.type = t.value; opiObj.name = t.selectedOptions[0] ? t.selectedOptions[0].textContent : t.value;
          opiObj.config = JSON.parse(JSON.stringify(TRANSFORM_OP_DEFAULTS[t.value] || {}));
        }
        propsHtml(); return;
      }
      var outTypeId = t.getAttribute && t.getAttribute('data-out-type');
      if (outTypeId != null && n && Array.isArray(n.config.outputs)) {
        var oti = Number(outTypeId); var otiObj = n.config.outputs[oti];
        if (otiObj) { otiObj.type = t.value; otiObj.config = JSON.parse(JSON.stringify(TRANSFORM_OUTPUT_DEFAULTS[t.value] || {})); }
        propsHtml(); return;
      }
      var markOp = t.getAttribute && t.getAttribute('data-mark-op');
      if (markOp && n && t.type === 'checkbox') {
        var wcfg = (n.config.write && typeof n.config.write === 'object') ? n.config.write : (n.config.write = {});
        var ops = Array.isArray(wcfg.markOps) ? wcfg.markOps : [];
        var at = ops.indexOf(markOp);
        if (t.checked && at < 0) { ops.push(markOp); }
        if (!t.checked && at >= 0) { ops.splice(at, 1); }
        wcfg.markOps = ops;
        return;
      }
      var outKey = t.getAttribute && t.getAttribute('data-out');
      var ruleKey = t.getAttribute && t.getAttribute('data-rule');
      if ((outKey || ruleKey) && t.tagName === 'SELECT' && n) {
        var idx = Number(t.getAttribute('data-idx'));
        var arrKey = outKey ? 'outputs' : 'rules';
        if (!Array.isArray(n.config[arrKey])) { n.config[arrKey] = []; }
        var item = n.config[arrKey][idx];
        if (item) { item[outKey || ruleKey] = t.value; }
        return;
      }
      if (act === 'node-type' && n) { var m = typeMeta(t.value); n.type = m.type; n.ui.icon = m.icon; n.ui.color = m.color; activeTab = ''; render(); }
      else if (act === 'node-enabled' && n) { n.enabled = t.checked; render(); }
      else if (act === 'edge-enabled' && selectedEdge) { var e4 = edgeById(selectedEdge); if (e4) { e4.enabled = t.checked; render(); } }
      else if (act === 'edge-condition' && selectedEdge) { var e5 = edgeById(selectedEdge); if (e5) { e5.condition = t.value; renderEdges(); } }
    });
    if (props) props.addEventListener('click', function (e) {
      var b = e.target.closest('button, .dag-tab'); if (!b) return;
      var tab = b.getAttribute && b.getAttribute('data-tab');
      if (tab) { activeTab = tab; propsHtml(); return; }
      var act = b.getAttribute('data-act');
      var del = b.getAttribute('data-edge-del');
      if (del) { removeEdge(del); return; }
      if (act === 'edge-cond' && selectedEdge) {
        var cond = edgeCond(b.getAttribute('data-cond'));
        var ec = edgeById(selectedEdge);
        if (ec) { ec.condition = cond.value; renderEdges(); propsHtml(); status('连线状态：' + cond.label); }
        return;
      }
      if (act === 'sql-source-refresh') {
        loadSqlSources(true, function () { propsHtml(); status('数据源列表已刷新（可用 ' + sqlSources.length + ' 个）'); });
        return;
      }
      if (act === 'sql-preview') { runSqlPreview(); return; }
      if (act === 'vr-group-add' && selectedNode) {
        var vop = nodeById(selectedNode);
        if (vop && vop.type === 'data_transform') {
          if (!Array.isArray(vop.config.fieldRules)) vop.config.fieldRules = [];
          var vrDef = TRANSFORM_OP_DEFAULTS.value_replace.fieldRules[0];
          vop.config.fieldRules.push(JSON.parse(JSON.stringify(vrDef)));
          propsHtml();
        }
        return;
      }
      if (act === 'lm-close') { showLinkMgr = false; propsHtml(); return; }
      if (act === 'lm-open') { showLinkMgr = true; selectedNode = null; selectedEdge = null; propsHtml(); return; }
      if (act === 'transform-open-sub') { if (selectedNode) { openSubCanvas(selectedNode); } return; }
      if (act === 'lm-del') { removeEdge(b.getAttribute('data-edge')); propsHtml(); return; }
      if (act === 'lm-add') {
        var ff = $('lmFrom'), tt2 = $('lmTo'), lb = $('lmLabel'), cd = $('lmCond');
        var newE = addEdge(ff ? ff.value : '', tt2 ? tt2.value : '', lb ? lb.value : '', true,
          { condition: cd ? cd.value : 'ON_SUCCESS' });
        if (newE) { showLinkMgr = true; selectedEdge = null; selectedNode = null; propsHtml(); }
        return;
      }
      var n = selectedNode ? nodeById(selectedNode) : null;
      var idx = Number(b.getAttribute('data-idx'));
      if (act === 'param-preview') { runPreview('param'); return; }
      if (act === 'data-preview') { runPreview('data'); return; }
      if (act === 'sync-preview') { runPreview('sync'); return; }
      if (act === 'transform-preview') { runPreview('transform'); return; }
      if (act === 'sync-refetch' && n) { refetchSyncFields(n); return; }
      // 2026-11-24 数据转换：算子 / 分发分支 / 输出节点操作
      if (act === 'op-add' && n) {
        if (!Array.isArray(n.config.operators)) n.config.operators = [];
        n.config.operators.push({ id: uid('op'), name: '字段设置', type: 'field_settings', enabled: true,
          config: JSON.parse(JSON.stringify(TRANSFORM_OP_DEFAULTS.field_settings)) });
        propsHtml(); return;
      }
      if ((act === 'op-del' || act === 'op-up' || act === 'op-down') && n && Array.isArray(n.config.operators)) {
        if (act === 'op-del') n.config.operators.splice(idx, 1);
        else {
          var swap = idx + (act === 'op-up' ? -1 : 1);
          if (swap >= 0 && swap < n.config.operators.length) {
            var tmp = n.config.operators[idx]; n.config.operators[idx] = n.config.operators[swap]; n.config.operators[swap] = tmp;
          }
        }
        propsHtml(); return;
      }
      if (act === 'br-add' && n) {
        if (!n.config.distribution || typeof n.config.distribution !== 'object') n.config.distribution = {};
        if (!Array.isArray(n.config.distribution.branches)) n.config.distribution.branches = [];
        n.config.distribution.branches.push({ name: '', columns: [], output: '', conditions: { logic: 'AND', items: [] } });
        propsHtml(); return;
      }
      if (act === 'br-del' && n && n.config.distribution && Array.isArray(n.config.distribution.branches)) {
        n.config.distribution.branches.splice(idx, 1); propsHtml(); return;
      }
      if (act === 'out-t-add' && n) {
        if (!Array.isArray(n.config.outputs)) n.config.outputs = [];
        n.config.outputs.push({ id: uid('out'), name: 'DB表输出', type: 'db', branch: '',
          config: JSON.parse(JSON.stringify(TRANSFORM_OUTPUT_DEFAULTS.db)) });
        propsHtml(); return;
      }
      if (act === 'out-t-del' && n && Array.isArray(n.config.outputs)) {
        n.config.outputs.splice(idx, 1); propsHtml(); return;
      }
      if (act === 'transform-help') {
        fetch('/api/fdl/transform/catalog').then(function (r) { return r.json(); }).then(function (j) {
          var lines = (j.operators || []).map(function (o) { return o.name + '：' + o.desc; });
          window.alert('FDL 数据转换算子（本地已实现）\n\n' + lines.join('\n'));
        }).catch(function (e) { toastMsg('读取算子目录失败：' + e.message); });
        return;
      }
      if (act === 'transform-wsdl' && n) {
        var wsdlInput = $('dagWsdlUrlInput');
        var wsdlUrl = wsdlInput ? wsdlInput.value.trim() : '';
        var hintW = $('dagWsdlHint');
        if (!wsdlUrl) { if (hintW) hintW.textContent = '请先填写 WSDL URL（当前不支持文件上传）'; return; }
        if (hintW) hintW.textContent = '解析中…';
        fetch('/api/fdl/transform/wsdl/import', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ wsdlUrl: wsdlUrl.trim() })
        }).then(function (r) { return r.json(); }).then(function (j) {
          if (!j.ok) { if (hintW) hintW.textContent = '导入失败：' + (j.error || ''); return; }
          var s = n.config.source || (n.config.source = {});
          s.webservice = { enabled: true, wsdlUrl: wsdlUrl.trim(), wsdlContent: '',
            operation: (j.operations || [])[0] ? j.operations[0].name : '', soapAction: j.soapAction || '' };
          s.url = j.endpoint || s.url;
          s.method = 'POST';
          s.body = j.bodyTemplate || s.body;
          s.headers = { 'Content-Type': j.contentType || 'text/xml; charset=utf-8' };
          var box = $('dagWsdlBox');
          if (box) box.innerHTML = '<div class="hint">已解析 ' + (j.operations || []).length +
            ' 个操作，端点：' + esc(j.endpoint || '未解析') + '。请求体已生成，请把 ? 替换为值或 ${参数}。</div>';
          if (hintW) hintW.textContent = '导入成功';
          propsHtml();
        }).catch(function (e) { if (hintW) hintW.textContent = '导入异常：' + e.message; });
        return;
      }
      // F2-6-J：三来源页签的实机动作（Params 增删 + DB 测试连接）
      if (act === 'sync-param-add' && n) {
        var spCfg = (n.config.source && typeof n.config.source === 'object') ? n.config.source : (n.config.source = {});
        if (!Array.isArray(spCfg.params)) { spCfg.params = []; }
        spCfg.params.push({ name: '', value: '' }); propsHtml(); return;
      }
      if (act === 'sync-param-del' && n) {
        var spCfg2 = (n.config.source && typeof n.config.source === 'object') ? n.config.source : null;
        if (spCfg2 && Array.isArray(spCfg2.params)) { spCfg2.params.splice(idx, 1); }
        propsHtml(); return;
      }
      if (act === 'sync-source-test' && n) {
        var spCode = String((n.config.source || {}).connection || '').trim();
        var spHint = $('dagSyncSourceTestHint');
        if (!spCode) { if (spHint) { spHint.textContent = '请先填写数据连接'; } return; }
        if (spHint) { spHint.textContent = '测试中…'; }
        fetch('/api/fdl/source/test', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ code: spCode })
        }).then(function (r) { return r.json(); }).then(function (j) {
          if (spHint) { spHint.textContent = j.ok ? ('测试通过：' + spCode) : ('测试失败：' + (j.error || '未知错误')); }
        }).catch(function (e) { if (spHint) { spHint.textContent = '测试异常：' + e.message; } });
        return;
      }
      if (act === 'map-add' && n) {
        var mcfg = (n.config.mapping && typeof n.config.mapping === 'object') ? n.config.mapping : (n.config.mapping = {});
        if (!Array.isArray(mcfg.items)) { mcfg.items = []; }
        mcfg.items.push({ source: '', sourceType: '', target: '', targetType: '', comment: '', pk: false, notNull: false, partition: false });
        propsHtml(); return;
      }
      if (act === 'map-del' && n && n.config.mapping && Array.isArray(n.config.mapping.items)) {
        n.config.mapping.items.splice(idx, 1); propsHtml(); return;
      }
      if (act === 'loop-condition' && n) { showLoopCondition(n); return; }
      if (act === 'loop-body-select') {
        var cSel = nodeById(t.getAttribute('data-id'));
        if (cSel) { selectedNode = cSel.id; selectedEdge = null; activeTab = '节点信息'; render(); }
        return;
      }
      if (act === 'loop-body-out') {
        var cOut = nodeById(t.getAttribute('data-id'));
        if (cOut) { reparent(cOut, null); propsHtml(); }
        return;
      }
      if (act === 'loop-body-del') {
        var cDel = nodeById(t.getAttribute('data-id'));
        if (cDel) { removeNode(cDel.id); propsHtml(); }
        return;
      }
      if (act === 'loop-body-fit' && n) { autoLayout(); propsHtml(); return; }
      if (act === 'node-unchain' && n && n.parent) {
        var pOld = nodeById(n.parent), aOld = absPos(n);
        reparent(n, null);
        n.ui.x = clamp(aOld.x + (pOld ? pOld.ui.w + 24 : 0), 0, CANVAS_W - nodeSize(n).w);
        n.ui.y = clamp(aOld.y, 0, CANVAS_H - nodeSize(n).h);
        render(); propsHtml(); return;
      }
      if (act === 'out-add' && n) {
        if (!Array.isArray(n.config.outputs)) { n.config.outputs = []; }
        n.config.outputs.push({ field: '', param: '', type: 'string', default: '',
          valueSource: { mode: 'column', column: '' }, rowScope: 'all', quote: false, debugValue: '' });
        propsHtml(); return;
      }
      if (act === 'out-del' && n && Array.isArray(n.config.outputs)) { n.config.outputs.splice(idx, 1); propsHtml(); return; }
      if (act === 'rule-add' && n) {
        if (!Array.isArray(n.config.rules)) { n.config.rules = []; }
        n.config.rules.push({ field: '', op: 'eq', value: '', branch: '' });
        propsHtml(); return;
      }
      if (act === 'rule-del' && n && Array.isArray(n.config.rules)) { n.config.rules.splice(idx, 1); propsHtml(); return; }
      if (act === 'node-del' && selectedNode) removeNode(selectedNode);
      else if (act === 'edge-del' && selectedEdge) removeEdge(selectedEdge);
      else if (act === 'start-link' && selectedNode) {
        linkMode = { id: selectedNode, dir: 'out' }; linkSource = selectedNode; showLinkMgr = false;
        status('点选模式：点击下游节点完成连线，Esc 取消'); render();
      }
      else if (act === 'start-link-in' && selectedNode) {
        linkMode = { id: selectedNode, dir: 'in' }; linkSource = selectedNode; showLinkMgr = false;
        status('点选模式：点击上游节点完成连线，Esc 取消'); render();
      }
    });

    var btnLoad = $('dagLoad');
    if (btnLoad) btnLoad.onclick = loadFromTextarea;
    var btnSave = $('dagSave');
    if (btnSave) btnSave.onclick = save;
    var btnLayout = $('dagLayout');
    if (btnLayout) btnLayout.onclick = autoLayout;
    var btnSample = $('dagSample');
    if (btnSample) btnSample.onclick = sample;
    var btnClear = $('dagClear');
    if (btnClear) btnClear.onclick = function () { if (confirm('清空画布？')) { nodes = []; edges = []; seqCounter = 1; render(); } };
    var btnCancel = $('dagCancelLink');
    if (btnCancel) btnCancel.onclick = function () {
      linking = null; linkMode = null; linkSource = null; clearLinkHover(); render();
      status('已取消连线');
    };
    var btnLinkMgr = $('dagLinkMgr');
    if (btnLinkMgr) btnLinkMgr.onclick = function () {
      showLinkMgr = !showLinkMgr;
      if (showLinkMgr) { linking = null; linkMode = null; linkSource = null; selectedNode = null; selectedEdge = null; clearLinkHover(); }
      propsHtml(); renderEdges();
      status(showLinkMgr ? '连线管理：可新增、改接起点/终点、设置条件与启停' : '已关闭连线管理');
    };
    window.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' || e.key === 'Esc') {
        if (linking || linkMode || linkSource || showLinkMgr) {
          linking = null; linkMode = null; linkSource = null; showLinkMgr = false;
          clearLinkHover(); render(); status('已取消连线');
        }
      }
      if (e.key === 'Delete' || e.key === 'Backspace') {
        var tgt = e.target, tag = tgt && tgt.tagName ? String(tgt.tagName).toLowerCase() : '';
        // 在输入框/下拉框内编辑时不劫持按键，避免误删节点或连线
        if (tag === 'input' || tag === 'textarea' || tag === 'select' || (tgt && tgt.isContentEditable)) return;
        if (selectedEdge) {
          var de = edgeById(selectedEdge);
          var desc = de ? ((nodeById(de.from) || {}).name || '?') + ' → ' + ((nodeById(de.to) || {}).name || '?') : '';
          removeEdge(selectedEdge); status('已删除连线 ' + desc); e.preventDefault(); return;
        }
        if (selectedNode) {
          var sn = nodeById(selectedNode), sname = sn ? sn.name : '';
          removeNode(selectedNode); status('已删除节点 ' + sname); e.preventDefault();
        }
      }
    });
    var btnPublish = $('dagPublish');
    if (btnPublish) btnPublish.onclick = publish;
    var btnParams = $('dagParams');
    if (btnParams) btnParams.onclick = showParams;
    var btnVersions = $('dagVersions');
    if (btnVersions) btnVersions.onclick = versionPanel;
  }

  // ── 2026-11-24：数据转换独立画布（FDL 式算子子流程） ──
  // 子图只存 config.graph + config._subUi；主画布 _ui/body 不参与，避免三态步骤语义被污染。
  var SUB_GROUPS = [
    { name: '数据输入', items: [
      ['input_db', 'DB表输入', 'input'], ['input_api', 'API输入', 'input'],
      ['input_dataset', '数据集输入', 'input'], ['input_file', '文件输入', 'input'],
      ['input_dq', '检测结果输入', 'input'] ] },
    { name: '数据输出', items: [
      ['out_db', 'DB表输出', 'out'], ['out_api', 'API输出', 'out'],
      ['out_file', '文件输出', 'out'], ['out_param', '参数输出', 'out'] ] },
    { name: '连接', items: [
      ['join', '数据关联', 'op'], ['compare', '数据比对', 'op'], ['union', '上下合并', 'op'] ] },
    { name: '转换', items: [] },
    { name: '分发 / 其他', items: [
      ['branch', '条件分发', 'branch'], ['comment', '备注说明', 'comment'] ] }
  ];
  var SUB_KIND = {};
  SUB_GROUPS.forEach(function (g) {
    g.items.forEach(function (it) { SUB_KIND[it[0]] = { name: it[1], kind: it[2], group: g.name }; });
  });
  TRANSFORM_OPS.forEach(function (x) {
    if (!SUB_KIND[x[0]]) { SUB_KIND[x[0]] = { name: x[1], kind: 'op', group: '转换' }; SUB_GROUPS[3].items.push([x[0], x[1], 'op']); }
  });
  function subMeta(t) { return SUB_KIND[t] || { name: String(t || ''), kind: 'op', group: '转换' }; }
  function subDefault(type) {
    var meta = subMeta(type);
    if (meta.kind === 'input') {
      var kind = ({ input_db: 'db', input_api: 'api', input_dataset: 'dataset', input_file: 'file', input_dq: 'dq_result' })[type] || 'dataset';
      return { source: { kind: kind, database: 'postgresql', connection: '', configMode: 'sql',
        sql: 'select 1 as value', table: '', url: '', method: 'GET', params: [], headers: {}, body: '',
        responsePath: '', datasetType: '内置数据集', dataset: 't', datasetRows: [],
        fileType: 'csv', path: '', fileSource: 'local', hasHeader: true } };
    }
    if (meta.kind === 'out') {
      var ot = type.slice(4);
      return { name: meta.name, type: ot, branch: '', config: ot === 'db'
        ? { table: '', writeMode: 'upsert', pk: [] }
        : (ot === 'api' ? { url: '', method: 'POST' } : (ot === 'file' ? { path: '', fileType: 'csv' } : { param: '', type: 'string' })) };
    }
    if (meta.kind === 'branch') { return { enabled: true, branches: [] }; }
    if (meta.kind === 'comment') { return { text: '' }; }
    return clone(TRANSFORM_OP_DEFAULTS[type] || {});
  }
  /** 旧「四页签」配置 → 线性子图：输入/具名输入 → 算子 → 分发 → 输出 */
  function migrateTransformGraph(cfg) {
    if (!cfg || (cfg.graph && Array.isArray(cfg.graph.nodes))) { return false; }
    var ns = [], es = [], mainSeq = null, tail = null, pos = {};
    function put(type, name, conf, portName, linkFrom) {
      var n = { seq: ns.length + 1, type: type, name: name || subMeta(type).name };
      if (portName) { n.portName = String(portName); }
      n.config = clone(conf || subDefault(type));
      ns.push(n);
      pos[n.seq] = { x: 40 + ((ns.length - 1) % 3) * 220, y: 40 + Math.floor((ns.length - 1) / 3) * 120 };
      if (linkFrom) { es.push({ from: linkFrom, to: n.seq }); }
      return n;
    }
    var src = cfg.source && typeof cfg.source === 'object' ? cfg.source : null;
    if (src && src.kind) {
      var it = ({ db: 'input_db', api: 'input_api', dataset: 'input_dataset', file: 'input_file', dq_result: 'input_dq' })[String(src.kind).toLowerCase()] || 'input_dataset';
      var first = put(it, '数据输入', { source: clone(src) }, 'main');
      mainSeq = first.seq; tail = first.seq;
    }
    (Array.isArray(cfg.inputs) ? cfg.inputs : []).forEach(function (inp) {
      if (!inp || typeof inp !== 'object' || !inp.name) { return; }
      put('input_' + ({ db: 'db', api: 'api', dataset: 'dataset', file: 'file', dq_result: 'dq' })[String((inp.source || {}).kind || 'dataset').toLowerCase()],
        inp.name || '具名输入', { source: clone(inp.source || inp) }, inp.name);
    });
    (Array.isArray(cfg.operators) ? cfg.operators : []).forEach(function (op) {
      if (!op || !op.type) { return; }
      var n = put(op.type, op.name || subMeta(op.type).name, clone(op.config || {}), '', tail);
      tail = n.seq;
    });
    if (cfg.distribution && cfg.distribution.enabled) {
      var b = put('branch', '数据分发', clone(cfg.distribution), '', tail); tail = b.seq;
    }
    (Array.isArray(cfg.outputs) ? cfg.outputs : []).forEach(function (o) {
      if (!o || !o.type) { return; }
      put('out_' + o.type, o.name || ('输出 ' + (ns.length + 1)), clone(o), '', tail);
    });
    if (!ns.length) {
      var seed = put('input_dataset', '数据集输入', subDefault('input_dataset'), 'main');
      mainSeq = seed.seq; tail = seed.seq;
    }
    cfg.graph = { nodes: ns, edges: es };
    cfg._subUi = { pos: pos, zoom: 100, drawerH: 260 };
    return true;
  }

  var sub = { active: false, hostId: null, nodes: [], edges: [], pos: {},
              selected: null, selectedEdge: null, tab: '配置', linking: null, drag: null, seq: 1, bound: false };
  function subNode(id) { for (var i = 0; i < sub.nodes.length; i++) { if (sub.nodes[i].id === id) return sub.nodes[i]; } return null; }
  function subSeq(s) { for (var i = 0; i < sub.nodes.length; i++) { if (Number(sub.nodes[i].seq) === Number(s)) return sub.nodes[i]; } return null; }
  var SUB_NODE_W = 138, SUB_NODE_H = 56;
  function setSubPath(obj, path, val) {
    var m = /^([A-Za-z_][\w]*)\[(\d+)\]\.(.+)$/.exec(String(path || ''));
    if (!m) { setCfg(obj, path, val); return; }
    if (!Array.isArray(obj[m[1]])) { obj[m[1]] = []; }
    var ix = Number(m[2]);
    while (obj[m[1]].length <= ix) { obj[m[1]].push({}); }
    if (!obj[m[1]][ix] || typeof obj[m[1]][ix] !== 'object') { obj[m[1]][ix] = {}; }
    obj[m[1]][ix][m[3]] = val;
  }
  function syncSubToNode() {
    var n = nodeById(sub.hostId); if (!n) { return null; }
    n.config.graph = { nodes: sub.nodes.map(function (x) {
      var o = { seq: Number(x.seq), type: x.type, name: x.name, config: clone(x.config) };
      if (x.portName) { o.portName = x.portName; }
      return o;
    }), edges: sub.edges.map(function (e) {
      var a = subNode(e.from), b = subNode(e.to);
      return { from: a ? Number(a.seq) : 0, to: b ? Number(b.seq) : 0, label: e.label || '' };
    }) };
    n.config._subUi = { pos: clone(sub.pos), zoom: 100, drawerH: sub.drawerH || 260 };
    return n;
  }
  function subPaletteHtml() {
    return SUB_GROUPS.filter(function (g) { return g.items.length; }).map(function (g) {
      return '<div class="fdl-sub-group"><div class="fdl-sub-group-title">' + esc(g.name) + '</div>' +
        g.items.map(function (it) {
          return '<button type="button" draggable="true" data-subtype="' + esc(it[0]) + '">' + esc(it[1]) + '</button>';
        }).join('') + '</div>';
    }).join('');
  }
  function subCurve(p, q) { return curvePath(p, q); }
  function subPoint(n, out) {
    var x = (sub.pos[n.id] || {}), px = Number(x && x.x) || 0, py = Number(x && x.y) || 0;
    return { x: px + (out ? SUB_NODE_W : 0), y: py + SUB_NODE_H / 2 };
  }
  function renderSubGraph() {
    var layer = $('fdlSubNodes'), svg = $('fdlSubEdges');
    if (!layer || !svg) { return; }
    layer.innerHTML = sub.nodes.map(function (n) {
      var meta = subMeta(n.type), p = sub.pos[n.id] || { x: 0, y: 0 };
      var cls = 'fdl-sub-node k-' + meta.kind + (sub.selected === n.id ? ' sel' : '') +
        (sub.linking && (sub.linking.anchor === n.id || sub.linking.target === n.id) ? ' link' : '');
      return '<div class="' + cls + '" data-id="' + n.id + '" style="left:' + (Number(p.x) || 0) + 'px;top:' + (Number(p.y) || 0) + 'px">' +
        '<span class="port in"></span><div class="nt">' + esc(n.seq + '. ' + n.name) + '</div>' +
        '<div class="nm">' + esc(meta.group + ' · ' + n.type) + '</div><span class="port out"></span></div>';
    }).join('');
    var defs = '<defs><marker id="fdlSubArrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M0 0 L10 5 L0 10 z" fill="#2563eb"></path></marker></defs>';
    var body = sub.edges.map(function (e) {
      var a = subNode(e.from), b = subNode(e.to); if (!a || !b) { return ''; }
      var d = subCurve(subPoint(a, true), subPoint(b, false));
      return '<g data-id="' + e.id + '"><path class="edge-hit" data-id="' + e.id + '" d="' + d + '"></path>' +
        '<path class="edge-line" data-id="' + e.id + '" d="' + d + '" marker-end="url(#fdlSubArrow)"></path></g>';
    }).join('');
    var ghost = '';
    if (sub.linking && sub.linking.pt) {
      var an = subNode(sub.linking.anchor);
      if (an) {
        var p = sub.linking.dir === 'out' ? subPoint(an, true) : sub.linking.pt;
        var q = sub.linking.dir === 'out' ? sub.linking.pt : subPoint(an, false);
        ghost = '<path class="edge-ghost" d="' + curvePath(p, q) + '"></path>';
      }
    }
    svg.innerHTML = defs + body + ghost;
  }
  function subRowsTable(j) {
    var cols = j.columns || [];
    return '<table class="dag-out-table"><thead><tr><th>#</th>' + cols.map(function (c) { return '<th>' + esc(c) + '</th>'; }).join('') + '</tr></thead><tbody>' +
      (j.rows || []).map(function (r, i) { return '<tr><td>' + (i + 1) + '</td>' + cols.map(function (c) { return '<td>' + esc(r[c] == null ? '' : r[c]) + '</td>'; }).join('') + '</tr>'; }).join('') +
      '</tbody></table><div class="hint">显示前 ' + (j.rows || []).length + ' / ' + (j.rowCount || 0) + ' 行。</div>';
  }
  function renderSubDrawer() {
    var box = $('fdlSubProps'), hint = $('fdlSubHint'); if (!box) { return; }
    var n = sub.selected ? subNode(sub.selected) : null;
    var tabs = ['节点信息', '配置', '数据预览'];
    var h = '<div class="dag-tabs">' + tabs.map(function (t) {
      return '<div class="dag-tab' + (sub.tab === t ? ' on' : '') + '" data-sub-tab="' + esc(t) + '">' + esc(t) + '</div>';
    }).join('') + '</div>';
    if (!n) {
      h += '<div class="dag-hint" style="padding:12px">点击画布上的算子，在此单独配置。左侧拖入算子，端口拖拽连线；Del 删除选中节点或连线。</div>';
      if (hint) { hint.textContent = '未选中算子'; }
    } else if (sub.tab === '节点信息') {
      h += '<div class="dag-fields"><label><b>节点名称</b><input type="text" data-sub-key="name" value="' + esc(n.name) + '"></label>' +
        '<label><b>算子类型</b><input type="text" value="' + esc(n.type) + '" readonly></label>' +
        '<label><b>输入端口名（具名输入按此名引用）</b><input type="text" data-sub-key="portName" value="' + esc(n.portName || '') + '"></label>' +
        '<div class="row wide"><span class="hint">序号 ' + n.seq + ' · 入边 ' + sub.edges.filter(function (e) { return e.to === n.id; }).length +
        ' / 出边 ' + sub.edges.filter(function (e) { return e.from === n.id; }).length + '</span>' +
        '<button type="button" class="btn sm danger" data-sub-act="del-node">删除算子</button></div></div>';
      if (hint) { hint.textContent = n.seq + '. ' + n.name; }
    } else if (sub.tab === '配置') {
      var meta = subMeta(n.type);
      if (meta.kind === 'input') {
        var pseudo = { config: { source: n.config.source || {} } };
        h += transformSourceHtml(pseudo).replace('data-act="transform-preview"', 'data-sub-act="preview"');
      } else if (meta.kind === 'op') {
        var desc = ''; TRANSFORM_OPS.forEach(function (x) { if (x[0] === n.type) { desc = x[2] || ''; } });
        h += '<div class="dag-fields"><div class="wide hint">' + esc(desc || (n.type + ' 算子的内存处理配置')) + '</div>' +
          '<label class="wide"><b>算子配置 JSON</b><textarea style="min-height:110px" data-sub-cfg="op">' +
          esc(JSON.stringify(n.config, null, 2)) + '</textarea></label>' +
          (['join', 'compare', 'union', 'value_replace'].indexOf(n.type) >= 0 ? opStructHtml(n.type, n.config, 0) : '') + '</div>';
      } else if (meta.kind === 'out') {
        var oc = n.config.config || {};
        h += '<div class="dag-fields"><label><b>输出名称</b><input type="text" data-sub-key="name" value="' + esc(n.name) + '"></label>' +
          '<label><b>输出类型</b><input type="text" value="' + esc(n.config.type || '') + '" readonly></label>' +
          '<label><b>分发分支（空=主流）</b><input type="text" data-sub-key="branch" value="' + esc(n.config.branch || '') + '"></label>' +
          '<label class="wide"><b>去向配置 JSON</b><textarea style="min-height:130px" data-sub-cfg="out">' +
          esc(JSON.stringify(oc, null, 2)) + '</textarea></label></div>';
      } else if (meta.kind === 'branch') {
        h += '<div class="dag-fields"><div class="wide hint">分支条件 JSON 与「数据过滤」一致：{"enabled":true,"branches":[{"name":"A","columns":[],"conditions":{"logic":"AND","items":[]}}]}</div>' +
          '<label class="wide"><b>分发配置 JSON</b><textarea style="min-height:150px" data-sub-cfg="branch">' +
          esc(JSON.stringify(n.config, null, 2)) + '</textarea></label></div>';
      } else {
        h += '<div class="dag-fields"><label class="wide"><b>备注内容</b><textarea data-sub-key="text">' + esc(n.config.text || '') + '</textarea></label></div>';
      }
      if (hint) { hint.textContent = n.name + ' · 配置'; }
    } else {
      h += '<div class="dag-fields"><div class="row wide"><button type="button" class="btn sm" data-sub-act="preview">数据预览（只读）</button>' +
        '<span class="hint" id="fdlSubPreviewHint">运行整张子图取数+算子链，不写库、不调用输出。</span></div><div class="wide" id="fdlSubPreviewBox"></div></div>';
      if (hint) { hint.textContent = n.name + ' · 数据预览'; }
    }
    box.innerHTML = h;
  }
  function ensureSubDom() {
    if ($('fdlSubCanvas')) { return; }
    var d = document.createElement('div');
    d.id = 'fdlSubCanvas'; d.className = 'fdl-sub';
    d.innerHTML = '<div class="fdl-sub-head"><b>数据转换 · 算子画布</b>' +
      '<span class="fdl-sub-actions"><button type="button" class="btn sm" data-sub-act="layout">自动布局</button>' +
      '<button type="button" class="btn sm" data-sub-act="preview">数据预览</button>' +
      '<button type="button" class="btn sm" data-sub-act="save">保存任务</button>' +
      '<button type="button" class="btn sm ghost" data-sub-act="close">返回主画布</button></span></div>' +
      '<div class="fdl-sub-main"><div class="fdl-sub-palette" id="fdlSubPalette"></div>' +
      '<div class="fdl-sub-center"><div class="fdl-sub-canvas" id="fdlSubCanvasArea">' +
      '<svg class="fdl-sub-edges" id="fdlSubEdges"></svg><div class="fdl-sub-nodes" id="fdlSubNodes"></div></div>' +
      '<div class="fdl-sub-drawer"><div class="fdl-sub-drawer-head"><span id="fdlSubHint">未选中算子</span>' +
      '<span class="hint">拖入组件 · 端口连线 · Del 删除</span></div><div id="fdlSubProps"></div></div></div></div>';
    document.body.appendChild(d);
    bindSubEvents();
  }
  function addSubNode(type, x, y) {
    var meta = subMeta(type);
    var n = { id: uid('s'), seq: sub.seq++, type: type, name: meta.name, config: subDefault(type) };
    sub.nodes.push(n);
    sub.pos[n.id] = { x: Math.max(0, Math.round(x || 40)), y: Math.max(0, Math.round(y || 40)) };
    sub.selected = n.id; sub.selectedEdge = null; sub.tab = '配置';
    syncSubToNode(); renderSubGraph(); renderSubDrawer();
    status('已加入算子：' + n.name);
    return n;
  }
  function addSubEdge(from, to) {
    if (!from || !to || from === to) { return null; }
    var a = subNode(from), b = subNode(to); if (!a || !b) { return null; }
    if (sub.edges.some(function (e) { return e.from === from && e.to === to; })) { toastMsg('该连线已存在'); return null; }
    var seen = {}, stack = [to];
    while (stack.length) {
      var cur = stack.pop(); if (cur === from) { toastMsg('连线会形成环，已拒绝'); return null; }
      if (seen[cur]) { continue; } seen[cur] = 1;
      sub.edges.forEach(function (e) { if (e.from === cur) { stack.push(e.to); } });
    }
    var e = { id: uid('se'), from: from, to: to };
    sub.edges.push(e); syncSubToNode(); renderSubGraph();
    return e;
  }
  function removeSubSelection() {
    if (sub.selectedEdge) {
      sub.edges = sub.edges.filter(function (e) { return e.id !== sub.selectedEdge; });
      sub.selectedEdge = null;
    } else if (sub.selected) {
      var id = sub.selected;
      sub.nodes = sub.nodes.filter(function (n) { return n.id !== id; });
      sub.edges = sub.edges.filter(function (e) { return e.from !== id && e.to !== id; });
      delete sub.pos[id]; sub.selected = null;
    }
    syncSubToNode(); renderSubGraph(); renderSubDrawer();
  }
  function subPointFromEvent(e) {
    var c = $('fdlSubCanvasArea'), r = c.getBoundingClientRect();
    return { x: e.clientX - r.left + c.scrollLeft, y: e.clientY - r.top + c.scrollTop };
  }
  function subNodeAt(p, exclude) {
    for (var i = sub.nodes.length - 1; i >= 0; i--) {
      var n = sub.nodes[i]; if (n.id === exclude) { continue; }
      var q = sub.pos[n.id] || { x: 0, y: 0 };
      if (p.x >= q.x && p.x <= q.x + SUB_NODE_W && p.y >= q.y && p.y <= q.y + SUB_NODE_H) { return n; }
    }
    return null;
  }
  function runSubPreview() {
    syncSubToNode();
    var n = nodeById(sub.hostId); if (!n) { return; }
    var codeEl = $('t-code'), code = codeEl ? codeEl.value.trim() : '';
    if (!code) { toastMsg('请先填写任务 code'); return; }
    var hint = $('fdlSubPreviewHint'); if (hint) { hint.textContent = '预览中…'; }
    fetch(CFG.previewTransformUrl, {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ task_code: code, config: n.config, limit: 5, loop_index: 1 })
    }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { if (hint) { hint.textContent = '预览失败：' + (j.error || '未知错误'); } toastMsg('预览失败：' + (j.error || '')); return; }
      var box = $('fdlSubPreviewBox'); if (box) { box.innerHTML = subRowsTable(j); }
      if (hint) { hint.textContent = '只读预览成功，共 ' + (j.rowCount || 0) + ' 行'; }
      toastMsg('子画布预览成功');
    }).catch(function (e) { if (hint) { hint.textContent = '预览异常：' + e.message; } });
  }
  function openSubCanvas(id) {
    var n = nodeById(id); if (!n || n.type !== 'data_transform') { return false; }
    // mousedown(detail=2) / click 计时 / 原生 dblclick / 按钮 四条路径可能同时命中，只开一次
    if (sub.active && sub.hostId === id) { return true; }
    if (sub.active) { syncSubToNode(); }
    var migrated = migrateTransformGraph(n.config);
    sub.hostId = id; sub.active = true;
    sub.nodes = (n.config.graph.nodes || []).map(function (x) {
      var o = clone(x); o.id = uid('sn'); return o;
    });
    sub.edges = (n.config.graph.edges || []).map(function (e) { return { id: uid('se'), from: Number(e.from), to: Number(e.to), label: e.label || '' }; });
    sub.pos = {};
    var uiPos = ((n.config._subUi || {}).pos) || {};
    sub.nodes.forEach(function (x, i) {
      var p = uiPos[x.seq] || { x: 40 + (i % 3) * 220, y: 40 + Math.floor(i / 3) * 120 };
      sub.pos[x.id] = { x: Number(p.x) || 0, y: Number(p.y) || 0 };
    });
    sub.seq = sub.nodes.reduce(function (m, x) { return Math.max(m, Number(x.seq) || 0); }, 0) + 1;
    sub.selected = null; sub.selectedEdge = null; sub.tab = '配置';
    sub.drawerH = Number((n.config._subUi || {}).drawerH) || 260;
    ensureSubDom();
    var p = $('fdlSubPalette'); if (p) { p.innerHTML = subPaletteHtml(); }
    var d = $('fdlSubCanvas'); if (d) { d.style.display = 'flex'; }
    renderSubGraph(); renderSubDrawer();
    if (migrated) { status('旧数据转换配置已自动迁移为子画布图'); }
    return true;
  }
  function closeSubCanvas() {
    syncSubToNode(); sub.active = false;
    var d = $('fdlSubCanvas'); if (d) { d.style.display = 'none'; }
    render();
    status('已返回主画布');
  }
  function bindSubEvents() {
    if (sub.bound) { return; } sub.bound = true;
    var pal = $('fdlSubPalette');
    if (pal) {
      pal.addEventListener('dragstart', function (e) {
        var b = e.target.closest ? e.target.closest('button[data-subtype]') : null;
        if (!b || !e.dataTransfer) { return; }
        try { e.dataTransfer.setData('text/plain', 'subtype:' + b.getAttribute('data-subtype')); e.dataTransfer.effectAllowed = 'copy'; } catch (ignore) {}
      });
      pal.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('button[data-subtype]') : null;
        if (b) { addSubNode(b.getAttribute('data-subtype'), 60 + sub.nodes.length * 24, 60 + sub.nodes.length * 18); }
      });
    }
    var area = $('fdlSubCanvasArea');
    if (area) {
      area.addEventListener('dragover', function (e) { if (e.dataTransfer) { e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; } });
      area.addEventListener('drop', function (e) {
        var txt = e.dataTransfer ? (e.dataTransfer.getData('text/plain') || '') : '';
        var m = /^subtype:([a-z_]+)$/i.exec(String(txt).trim()); if (!m) { return; }
        e.preventDefault(); var p = subPointFromEvent(e);
        addSubNode(m[1], p.x - SUB_NODE_W / 2, p.y - SUB_NODE_H / 2);
      });
      area.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('.fdl-sub-node')) { return; }
        sub.selected = null; sub.selectedEdge = null; renderSubGraph(); renderSubDrawer();
      });
    }
    var layer = $('fdlSubNodes');
    if (layer) {
      layer.addEventListener('mousedown', function (e) {
        var el = e.target.closest ? e.target.closest('.fdl-sub-node') : null; if (!el) { return; }
        var id = el.getAttribute('data-id'), n = subNode(id); if (!n) { return; }
        var port = e.target.closest ? e.target.closest('.port') : null;
        if (port) {
          var p = subPointFromEvent(e);
          sub.linking = { dir: port.classList.contains('in') ? 'in' : 'out', anchor: id, sx: p.x, sy: p.y, pt: p, moved: false, target: null };
          sub.selected = id; sub.drag = null; e.preventDefault(); e.stopPropagation(); return;
        }
        var q = subPointFromEvent(e), pos = sub.pos[id] || { x: 0, y: 0 };
        sub.drag = { id: id, dx: q.x - pos.x, dy: q.y - pos.y };
        sub.selected = id; sub.selectedEdge = null; sub.tab = sub.tab || '配置';
        renderSubGraph(); renderSubDrawer(); e.preventDefault();
      });
      layer.addEventListener('click', function (e) {
        var el = e.target.closest ? e.target.closest('.fdl-sub-node') : null; if (!el) { return; }
        sub.selected = el.getAttribute('data-id'); sub.selectedEdge = null;
        renderSubGraph(); renderSubDrawer();
      });
    }
    var svg = $('fdlSubEdges');
    if (svg) {
      svg.addEventListener('click', function (e) {
        var p = e.target.closest ? e.target.closest('[data-id]') : null; if (!p) { return; }
        sub.selectedEdge = p.getAttribute('data-id'); sub.selected = null;
        renderSubGraph(); renderSubDrawer(); e.stopPropagation();
      });
      svg.addEventListener('dblclick', function (e) {
        var p = e.target.closest ? e.target.closest('[data-id]') : null; if (!p) { return; }
        sub.edges = sub.edges.filter(function (x) { return x.id !== p.getAttribute('data-id'); });
        sub.selectedEdge = null; syncSubToNode(); renderSubGraph(); renderSubDrawer();
      });
    }
    var props = $('fdlSubProps');
    if (props) {
      props.addEventListener('click', function (e) {
        var t = e.target, act = t.getAttribute && t.getAttribute('data-sub-act');
        var tab = t.getAttribute && t.getAttribute('data-sub-tab');
        if (tab) { sub.tab = tab; renderSubDrawer(); return; }
        if (act === 'del-node') { removeSubSelection(); return; }
        if (act === 'preview') { runSubPreview(); return; }
        if (act === 'layout') {
          var order = sub.nodes.map(function (n) { return n; });
          order.forEach(function (n, i) { sub.pos[n.id] = { x: 40 + (i % 5) * 185, y: 40 + Math.floor(i / 5) * 110 }; });
          syncSubToNode(); renderSubGraph(); return;
        }
        if (act === 'save') { syncSubToNode(); save(); return; }
        if (act === 'close') { closeSubCanvas(); return; }
        if (act === 'vr-group-add') {
          var n0 = sub.selected ? subNode(sub.selected) : null;
          if (n0 && n0.type === 'value_replace') {
            if (!Array.isArray(n0.config.fieldRules)) { n0.config.fieldRules = []; }
            n0.config.fieldRules.push({ fields: [], resultMode: 'replace_original', ruleType: 'replace',
              ruleSource: 'inline', inline: { matchMode: 'exact', entries: [] }, noMatch: { policy: 'keep_original' } });
            syncSubToNode(); renderSubDrawer();
          }
          return;
        }
      });
      function writeProp(e) {
        var t = e.target, n = sub.selected ? subNode(sub.selected) : null; if (!n) { return; }
        var key = t.getAttribute && t.getAttribute('data-sub-key');
        if (key) {
          if (key === 'name' || key === 'portName') { n[key] = t.value; }
          else { setCfg(n.config, key, t.value); }
          syncSubToNode(); if (key === 'name') { renderSubGraph(); renderSubDrawer(); }
          return;
        }
        var cfgPath = t.getAttribute && t.getAttribute('data-cfg');
        if (cfgPath) {
          var v = t.type === 'checkbox' ? !!t.checked : t.value;
          if (t.getAttribute('data-op-kind') === 'json') { try { v = JSON.parse(t.value); } catch (err) { /* 运行期 fail loud */ } }
          if (cfgPath === 'source.kind') {
            n.config.source = n.config.source || {}; n.config.source.kind = v;
            syncSubToNode(); renderSubDrawer(); return;
          }
          setCfg(n.config, cfgPath, v); syncSubToNode(); return;
        }
        var sk = t.getAttribute && t.getAttribute('data-op-key');
        if (sk) {
          var kind = t.getAttribute('data-op-kind'), sv;
          if (kind === 'bool') { sv = !!t.checked; }
          else if (kind === 'json') { try { sv = JSON.parse(t.value); } catch (err) { sv = t.value; } }
          else { sv = t.value; if (/^(fields|input|pk|keys|outputFields|rightFields|resultFields|columns)$/.test(sk) && String(sv).indexOf(',') > 0) { sv = String(sv).split(','); } }
          setSubPath(n.config, sk, sv); syncSubToNode(); return;
        }
        var sc = t.getAttribute && t.getAttribute('data-sub-cfg');
        if (sc) {
          var cv; try { cv = JSON.parse(t.value); } catch (err) { cv = t.value; }
          if (sc === 'out') { n.config.config = cv; } else { n.config = cv; }
          syncSubToNode(); return;
        }
      }
      props.addEventListener('input', writeProp);
      props.addEventListener('change', writeProp);
    }
    var root = $('fdlSubCanvas');
    if (root) {
      root.addEventListener('click', function (e) {
        if (!e.target.closest || !e.target.closest('.fdl-sub-head')) { return; }
        var a = e.target && e.target.getAttribute ? e.target.getAttribute('data-sub-act') : null;
        if (a === 'layout') {
          sub.nodes.forEach(function (n, i) { sub.pos[n.id] = { x: 40 + (i % 5) * 185, y: 40 + Math.floor(i / 5) * 110 }; });
          syncSubToNode(); renderSubGraph();
        } else if (a === 'preview') { runSubPreview(); }
        else if (a === 'save') { syncSubToNode(); save(); }
        else if (a === 'close') { closeSubCanvas(); }
      });
    }
    window.addEventListener('mousemove', function (e) {
      if (!sub.active) { return; }
      if (sub.linking) {
        var p = subPointFromEvent(e); sub.linking.pt = p;
        if (Math.abs(p.x - sub.linking.sx) + Math.abs(p.y - sub.linking.sy) > 6) { sub.linking.moved = true; }
        var cand = subNodeAt(p, sub.linking.anchor);
        sub.linking.target = cand ? cand.id : null;
        renderSubGraph();
        return;
      }
      if (sub.drag) {
        var q = subPointFromEvent(e), n = subNode(sub.drag.id);
        if (!n) { sub.drag = null; return; }
        sub.pos[n.id] = { x: Math.max(0, Math.round(q.x - sub.drag.dx)), y: Math.max(0, Math.round(q.y - sub.drag.dy)) };
        var el = layer ? layer.querySelector('[data-id="' + n.id + '"]') : null;
        if (el) { el.style.left = sub.pos[n.id].x + 'px'; el.style.top = sub.pos[n.id].y + 'px'; }
        renderSubGraph();
      }
    });
    window.addEventListener('mouseup', function (e) {
      if (!sub.active) { return; }
      if (sub.linking) {
        var lk = sub.linking; sub.linking = null;
        if (lk.moved && lk.target) {
          var f = lk.dir === 'out' ? lk.anchor : lk.target;
          var t = lk.dir === 'out' ? lk.target : lk.anchor;
          addSubEdge(f, t);
        }
        renderSubGraph(); e.preventDefault(); return;
      }
      if (sub.drag) { sub.drag = null; syncSubToNode(); }
    });
    window.addEventListener('keydown', function (e) {
      if (!sub.active) { return; }
      var tag = e.target && e.target.tagName ? String(e.target.tagName).toLowerCase() : '';
      if (tag === 'input' || tag === 'textarea' || tag === 'select' || (e.target && e.target.isContentEditable)) { return; }
      if (e.key === 'Escape' || e.key === 'Esc') { sub.linking = null; sub.drag = null; renderSubGraph(); }
      if (e.key === 'Delete' || e.key === 'Backspace') { removeSubSelection(); e.preventDefault(); }
    });
  }

  window.DAGDesigner = {
    init: function () { bind(); render(); },
    refresh: render,
    loadFromTextarea: loadFromTextarea,
    loadSteps: loadSteps,
    exportSteps: exportSteps,
    save: save,
    publish: publish,
    showParams: showParams,
    versionPanel: versionPanel,
    propsHtml: propsHtml,
    autoLayout: autoLayout,
    /* SQL 脚本节点入口：判据脚本可注入数据源列表并检查配置面板 */
    sqlNode: {
      html: function () { return $('dagProps') ? $('dagProps').innerHTML : ''; },
      setSources: function (list) {
        sqlSources = Array.isArray(list) ? list.filter(usableSqlSource) : [];
        sqlSourcesLoaded = true; sqlSourcesAttempted = true; propsHtml();
      },
      sourceOptions: sqlSourceOptions,
      previewUrl: function () { return CFG.previewSqlUrl; }
    },
    /* 连线能力入口：供判据脚本与集成方读取/驱动，不改变序列化格式 */
    links: {
      add: addEdge,
      remove: removeEdge,
      can: canLink,
      list: function () { return edges.map(function (e) { return clone(e); }); },
      managerHtml: linkManagerHtml,
      setManager: function (v) { showLinkMgr = !!v; propsHtml(); },
      edgeHtml: function () { var s = $('dagEdges'); return s ? s.innerHTML : ''; }
    },
    /* 数据转换独立画布：供判据脚本与集成方驱动，不改变主画布序列化 */
    subCanvas: {
      open: openSubCanvas,
      close: closeSubCanvas,
      migrate: migrateTransformGraph,
      add: addSubNode,
      link: function (a, b) {
        var na = subSeq(a) || subNode(a), nb = subSeq(b) || subNode(b);
        return addSubEdge(na ? na.id : null, nb ? nb.id : null);
      },
      active: function () { return sub.active; },
      selected: function () { return sub.selected; },
      nodes: function () { return sub.nodes.map(function (n) { return clone(n); }); },
      edges: function () { return sub.edges.map(function (e) { return clone(e); }); },
      graph: function () { syncSubToNode(); return clone(nodeById(sub.hostId) ? nodeById(sub.hostId).config.graph : {}); },
      html: function () { var d = $('fdlSubCanvas'); return d ? d.innerHTML : ''; },
      drawerHtml: function () { var d = $('fdlSubProps'); return d ? d.innerHTML : ''; },
      select: function (id) { var n = subSeq(id) || subNode(id); sub.selected = n ? n.id : id; renderSubGraph(); renderSubDrawer(); },
      remove: removeSubSelection
    },
    /* GF06：新 APP 复用画布时覆盖端点/附加载荷；不调用则保持 GF01 默认 */
    configure: function (opts) {
      if (!opts || typeof opts !== 'object') { return; }
      ['draftSaveUrl', 'publishUrl', 'previewParamUrl', 'previewSyncUrl', 'previewTransformUrl', 'previewSqlUrl', 'extraPayload'].forEach(function (k) {
        if (Object.prototype.hasOwnProperty.call(opts, k)) { CFG[k] = opts[k]; }
      });
    }
  };

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { window.DAGDesigner.init(); }); }
  else { window.DAGDesigner.init(); }
})();
