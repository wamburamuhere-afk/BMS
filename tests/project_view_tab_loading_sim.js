// Used by tests/test_project_view_tab_loading_cli.php (needs node). Plays the
// project details page's tab-only list loading through open, tab switch, save,
// deep link, failure and print, with a tiny stand-in for the page.
// Simulates the lists state machine in pv_js_01.js with a tiny fake page.
const fs = require('fs'); const vm = require('vm');
const src = fs.readFileSync(require('path').join(__dirname, '..', 'assets/js/project_view/pv_js_01.js'), 'utf8');
const start = src.indexOf('function loadProjectDetails()');
const end = src.indexOf('// Inventory tab:');
const code = src.slice(start, end);

let fails = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) fails++; };
function make() {
  const LISTBOX = ['salesOrdersTableFull','invoicesTableFull','purchasesTableFull','procOrdersTable','procGRNTable','procDNTable','procDOTable','procReturnsTable','procDebitNotesTable','procRFQTable'];
  const panes = { overview: { boxes: [] }, sales: { boxes: ['salesOrdersTableFull'] }, 'proc-orders': { boxes: ['procOrdersTable'] }, expenses: { boxes: [] } };
  const boxHtml = {}; let active = 'overview';
  const pending = []; // ajax calls
  const handlers = [];
  const draws = [];
  function wrapPanes(list) {
    const o = { length: list.length, _l: list,
      filter(fn) { return wrapPanes(list.filter(p => fn.call({ __pane: p }))); },
      first() { return wrapPanes(list.slice(0, 1)); },
      find() { const b = []; list.forEach(p => panes[p].boxes.forEach(x => b.push(x))); return wrapBoxes(b); } };
    return o;
  }
  function wrapBoxes(b) { return { length: b.length, each(fn) { b.forEach(id => fn.call({ id, set innerHTML(v) { boxHtml[id] = v; } })); }, html(v) { b.forEach(id => boxHtml[id] = v); return this; }, find() { return { text() {}, on() {} }; } }; }
  const $ = function (x) {
    if (x === '.tab-pane.active') return wrapPanes([active]);
    if (x && x.__pane) return wrapPanes([x.__pane]);
    if (typeof x === 'string' && x[0] === '#') { const id = x.slice(1); return panes[id] ? wrapPanes([id]) : { length: 0 }; }
    if (x && x.__tab) return { attr(n) { return n === 'data-bs-target' ? '#' + x.__tab : undefined; } };
    if (x && x.id) return wrapBoxes([x.id]);
    if (x === document) return { on(ev, fn) { handlers.push(fn); } };
    return { on() {}, html() {}, find() { return { text() {}, on() {} }; } };
  };
  const document = {};
  $.ajax = function (o) { const call = { o, done: null, fail: null }; pending.push(call); const p = { done(f) { call.done = f; return p; }, fail(f) { call.fail = f; return p; } }; return p; };
  const ctx = { $, document, console, setTimeout: (f) => f(), window: {}, projectId: 3, projectData: null,
    BMSSkeleton: { html: () => 'SKEL', load(opts) { pending.push({ summary: true, opts }); } },
    renderProject() {}, renderTables() { draws.push('tables'); } };
  ['renderSalesOrdersFull','renderInvoicesFull','renderPurchasesFull','renderPurchases','renderGRNs','renderDNs','renderDOs','renderReturns','renderProjectDebitNotes','renderRFQs'].forEach(n => ctx[n] = (d) => { draws.push(n + ':' + JSON.stringify(d)); boxHtml[n] = d; });
  ctx.window.BMSSkeleton = ctx.BMSSkeleton;
  vm.createContext(ctx);
  vm.runInContext(code + '\nthis.api={loadProjectDetails,pvWhenListsReady,get lists(){return _pvLists}, get drawn(){return _pvListsDrawn}};', ctx);
  ctx.projectData = null;
  return { ctx, api: ctx.api, pending, boxHtml, draws, setActive(p) { active = p; }, show(p) { active = p; handlers.forEach(h => h({ target: { __tab: p } })); },
    summary(i, ok = true) { const c = pending.splice(i, 1)[0]; if (!c.summary) throw 'not summary'; c.opts.onData({ success: true, data: {}, counts: {} }); },
    lists(i, tag, ok = true) { const c = pending.splice(i, 1)[0]; if (c.summary || c.o.data.part !== 'lists') throw 'not lists'; ok ? c.done({ success: true, sales_orders: tag, invoices: tag, rfqs: tag, purchase_orders: tag, grns: tag, dns: tag, dos: tag, purchase_returns: tag, debit_notes: tag }) : c.fail(); } };
}

// 1. Plain open on overview
let P = make(); P.api.loadProjectDetails();
ok(P.pending.length === 1 && P.pending[0].summary && P.pending[0].opts.ajax.data.part === 'summary', 'open: only the summary is requested first');
P.summary(0);
ok(P.pending.length === 1 && P.pending[0].o.data.part === 'lists', 'open: lists requested right after the summary');
ok(!P.draws.some(d => d.startsWith('renderSales')), 'open: no list table built yet');
P.lists(0, 'A');
ok(!P.draws.some(d => d.startsWith('renderSales')), 'lists arrived while on overview: still not built');
ok(P.ctx.projectData && P.ctx.projectData.sales_orders === 'A', 'projectData gets the lists too');
P.show('sales');
const order = P.draws.filter(d => d.startsWith('render')).map(d => d.split(':')[0]);
ok(JSON.stringify(order) === JSON.stringify(['renderSalesOrdersFull','renderInvoicesFull','renderPurchasesFull','renderPurchases','renderGRNs','renderDNs','renderDOs','renderReturns','renderProjectDebitNotes','renderRFQs']), 'opening Sales builds all nine lists, in the old order');
const n1 = P.draws.length; P.show('proc-orders'); P.show('expenses');
ok(P.draws.length === n1, 'switching between list tabs does not rebuild');

// 2. Save while on a list tab: reload, no stale rows
P.setActive('sales'); P.draws.length = 0; P.api.loadProjectDetails();
ok(P.boxHtml.salesOrdersTableFull === 'SKEL', 'save on Sales: its table shows the loading placeholder, not old rows');
ok(P.pending.length === 2, 'save on Sales: summary and lists requested together');
const li = P.pending.findIndex(c => !c.summary); P.lists(li, 'B'); P.summary(0);
ok(P.pending.length === 0, 'save on Sales: no extra lists request');
ok(P.draws.some(d => d === 'renderSalesOrdersFull:"B"'), 'save on Sales: rebuilt with the new rows');
ok(P.ctx.projectData.sales_orders === 'B', 'save on Sales: projectData has the new rows even though the lists came first');

// 3. Save on overview while an old lists answer is still on its way
P = make(); P.api.loadProjectDetails(); P.summary(0); // lists request #1 in flight
P.api.loadProjectDetails(); // a save happens
P.summary(P.pending.findIndex(c => c.summary));
ok(P.pending.filter(c => !c.summary).length === 2, 'save while lists in flight: a fresh lists request is made');
P.lists(0, 'OLD'); P.lists(0, 'NEW');
ok(P.api.lists && P.api.lists.sales_orders === 'NEW', 'only the newest lists answer is kept');
P.show('sales');
ok(P.draws.includes('renderSalesOrdersFull:"NEW"') && !P.draws.includes('renderSalesOrdersFull:"OLD"'), 'the old answer is never drawn');

// 4. Deep link to a list tab before the summary returns
P = make(); P.api.loadProjectDetails(); P.show('proc-orders');
ok(P.boxHtml.procOrdersTable === 'SKEL' && P.pending.filter(c => !c.summary).length === 1, 'deep link: placeholder and one lists request');
P.summary(0);
ok(P.pending.filter(c => !c.summary).length === 1, 'deep link: the summary does not ask again');
P.lists(0, 'C');
ok(P.draws.includes('renderPurchases:"C"'), 'deep link: drawn as soon as the lists arrive');

// 5. Lists fail, then a retry by opening the tab again
P = make(); P.api.loadProjectDetails(); P.summary(0); P.setActive('sales'); P.lists(0, null, false);
ok(P.boxHtml.salesOrdersTableFull && P.boxHtml.salesOrdersTableFull !== 'SKEL', 'failure on a list tab: an error with Retry is shown');
P.show('overview'); P.show('sales');
ok(P.pending.length === 1, 'failure: opening the tab again tries again');

// 6. Print while rows are loading
P = make(); P.api.loadProjectDetails(); P.summary(0); P.setActive('sales');
let printed = 0; const pr = () => { if (!P.api.pvWhenListsReady(pr)) return; printed++; };
pr(); ok(printed === 0, 'print on a loading list tab waits');
P.lists(0, 'D'); ok(printed === 1, 'print runs once the rows are drawn');
P.setActive('overview'); pr(); ok(printed === 2, 'print on a non-list tab is immediate');
// print waiting then failure: not retried in a loop
P = make(); P.api.loadProjectDetails(); P.summary(0); P.setActive('sales'); printed = 0;
pr(); P.lists(0, null, false); ok(printed === 0 && P.pending.length === 0, 'print waiting then failure: dropped, no request loop');

console.log(fails ? `${fails} failed` : 'all passed'); process.exit(fails ? 1 : 0);
