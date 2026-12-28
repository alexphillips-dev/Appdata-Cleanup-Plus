"use strict";
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const root = path.resolve(__dirname, '../source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus');
const locales = JSON.parse(fs.readFileSync(path.join(root, 'locales/locales.json'), 'utf8'));
const cases = JSON.parse(execFileSync('php', [path.join(__dirname, 'i18n_cases.php')], {encoding:'utf8', maxBuffer:10e6}));
const storedAudits = Object.fromEntries(Object.entries(cases).map(([locale, fixture]) => [locale, fixture.scheduled.audit]));
const histories = JSON.parse(execFileSync('php', [path.join(__dirname, 'i18n_cases.php'), '--history'], {input:JSON.stringify(storedAudits), encoding:'utf8', maxBuffer:10e6}));
const recordedTargetLabels = {lv_LV:'reģistrētie konteineru ceļi', sl_SI:'zabeležene poti vsebnikov', el_GR:'καταγεγραμμένες διαδρομές κοντέινερ', bs_BA:'zabilježene putanje kontejnera', th_TH:'เส้นทางคอนเทนเนอร์ที่บันทึกไว้'};
const source = name => fs.readFileSync(path.join(root, 'scripts', name), 'utf8');
const main = source('appdata.cleanup.plus.js');
assert.equal(main.split('$(init);').length, 2, 'Test harness must intercept only page initialization');
const hook = 'window.flow = {state:state, buildSectionMetaHtml:buildSectionMetaHtml, buildOperationContext:buildOperationContext, buildActionConfirmButtonText:buildActionConfirmButtonText, buildRestoreConflictDialogHtml:buildRestoreConflictDialogHtml, buildQuarantineSelectionSummaryText:buildQuarantineSelectionSummaryText, applyLocalCandidateState:applyLocalCandidateState, buildOperationPreviewHtml:buildOperationPreviewHtml, buildOperationProgressHtml:buildOperationProgressHtml, buildQuarantineActionConfirmHtml:buildQuarantineActionConfirmHtml, getPrimaryActionLabel:getPrimaryActionLabel};';
for (const [locale, definition] of Object.entries(locales)) {
  const fixture = cases[locale];
  const catalog = JSON.parse(fs.readFileSync(path.join(root, 'locales', locale + '.json'), 'utf8'));
  const window = {appdataCleanupPlusConfig:{catalog, plurals:fixture.plurals, languageTag:definition.tag}};
  const $ = function() { throw Error('Unexpected DOM access in presentation fixture'); };
  Object.assign($, {isArray:Array.isArray, isPlainObject:v=>!!v && typeof v==='object' && !Array.isArray(v), trim:v=>String(v||'').trim(), extend:Object.assign,
    grep:(a,f)=>a.filter(f), map:(a,f)=>Object.keys(a||{}).map(k=>f(a[k],k)).filter(v=>v!==null), inArray:(v,a)=>a.indexOf(v),
    each:(a,f)=>Object.keys(a||{}).forEach(k=>f(k,a[k]))});
  const context = vm.createContext({window, document:{}, jQuery:$, Intl, Date, console});
  vm.runInContext(source('appdata.cleanup.plus.shared.js'), context);
  vm.runInContext(source('appdata.cleanup.plus.panels.js'), context);
  vm.runInContext(main.replace('$(init);', hook), context);
  const ACP = window.AppdataCleanupPlus, flow = window.flow;
  const scheduled = fixture.scheduled;
  const warning = 'Purge schedules could not be saved. Existing timers may still be active.';
  const compound = '{message} ' + warning;
  for (const [index, original] of scheduled.before.entries()) {
    const failed = ['blocked', 'error'].includes(original.status);
    const english = original.message + (failed ? ' ' + warning : '');
    assert.equal(scheduled.execution.results[index].message, english, `${locale}: stable English action result`);
    assert.equal(scheduled.audit.results[index].message, english, `${locale}: stable English stored audit`);
    const base = index === 0 ? ACP.tr(original.message) : index === 1 ? ACP.tr('Delete failed: {error}').replace('{error}', '/mnt/user/Delete/<b>literal</b>\nraw error') : index === 2 ? original.message : ACP.tr('Path: {path}').replace('{path}', '/mnt/user/Delete');
    const expected = failed ? (catalog[compound] || compound).replace('{message}', base) : base;
    assert.equal(scheduled.immediate.results[index].message, expected, `${locale}: immediate scheduled-purge warning`);
    assert.equal(histories[locale].results[index].message, expected, `${locale}: fresh-request audit warning`);
    for (const field of ['id','status','path','name']) {
      assert.equal(scheduled.immediate.results[index][field], original[field], `${locale}: immediate literal ${field}`);
      assert.equal(histories[locale].results[index][field], original[field], `${locale}: history literal ${field}`);
    }
    assert.deepEqual(scheduled.pauseSaved.execution.results[index], original, 'Successful schedule save adds no warning');
    assert.equal(scheduled.registry[original.id].purgeAt, '2000-01-01T00:00:00Z', 'Failed save leaves timer unchanged');
    assert.equal(scheduled.pauseSaved.registry[original.id].purgeAt, failed ? '' : '2000-01-01T00:00:00Z');
  }
  assert.equal(scheduled.execution.summary.errors, scheduled.pauseSaved.execution.summary.errors + 1, 'Failed pause retains its extra error count');
  const scheduledHtml = ACP.buildAuditHistoryModalHtml({strings:{},state:{auditHistory:[histories[locale]]}});
  for (const result of histories[locale].results) assert.ok(scheduledHtml.includes(ACP.escapeHtml(result.message)), `${locale}: history displays escaped localized results`);
  assert.ok(!scheduledHtml.includes('<b>literal</b>'), 'Raw error markup must not become HTML');
  assert.equal(fixture.literalTarget.targetSummary, 'tracked container paths', 'User-supplied target names stay literal');
  if (Object.hasOwn(recordedTargetLabels, locale)) assert.equal(fixture.legacyTarget.targetSummary, recordedTargetLabels[locale], `${locale}: tracked means container paths the plugin recorded`);
  if (locale !== 'en_US') {
    assert.notEqual(fixture.legacyTarget.targetSummary, 'tracked container paths', `${locale}: legacy target summary translated`);
    assert.ok(!scheduled.immediate.results[0].message.includes('Purge schedules could not be saved'), `${locale}: immediate warning translated`);
    assert.ok(!histories[locale].results[0].message.includes('Purge schedules could not be saved'), `${locale}: stored warning translated`);
  }
  if (locale === 'zh_CN') {
    assert.equal(scheduled.immediate.results[0].message, '无法核实隔离来源。该文件夹留在原处。 未能保存定时删除计划，原有计划可能仍然有效。');
    assert.equal(histories[locale].results[0].message, scheduled.immediate.results[0].message);
    assert.equal(fixture.legacyTarget.targetSummary, '已记录的容器路径');
  }
  flow.state.settings = {enablePermanentDelete:false};
  assert.equal(flow.getPrimaryActionLabel(),catalog['Move selected folders to quarantine'],`${locale}: the primary action names the move`);
  const exampleFolder = {id:'folder',name:'Example',path:'/mnt/user/appdata/example',storageKind:'filesystem',canDelete:true};
  const exampleDataset = {...exampleFolder,id:'dataset',storageKind:'zfs',datasetName:'pool/appdata/example'};
  for (const [rows, label] of [
    [[exampleFolder], 'I confirm I want to permanently delete the selected folders. This action cannot be undone by this plugin.'],
    [[exampleDataset], 'I confirm I want to permanently destroy the selected datasets. This action cannot be undone by this plugin.'],
    [[exampleFolder, exampleDataset], 'I confirm I want to permanently remove the selected items. This action cannot be undone by this plugin.']
  ]) {
    const context = flow.buildOperationContext('delete', rows);
    context.deleteTargetLabelPlural = ACP.tr('datasets');
    const html = flow.buildOperationPreviewHtml(rows,context,{showConfirmationCheckbox:true});
    assert.ok(html.includes(ACP.escapeHtml(catalog[label])),`${locale}: checkbox wording follows the actual selection type`);
  }
  const quarantineHtml = flow.buildQuarantineActionConfirmHtml([exampleFolder],'purge');
  assert.ok(quarantineHtml.includes(ACP.escapeHtml(catalog['I confirm I want to permanently delete the selected quarantined folders. This action cannot be undone by this plugin.'])));
  flow.state.settings = {enablePermanentDelete:true,enableZfsDatasetDelete:true};
  flow.state.dockerRunning = true;
  flow.state.rows = [{id:'unverified',risk:'deletable',scanVerificationLocked:true,policyReason:'verification failure',status:'unverified',canDelete:false}];
  flow.applyLocalCandidateState(['unverified'],'ignore');
  assert.equal(flow.state.rows[0].ignoredReason,ACP.tr('Use Stop ignoring to include this folder in scan results again. This does not move or restore files.'),'Immediate ignore guidance describes visibility only');
  flow.applyLocalCandidateState(['unverified'],'unignore');
  assert.equal(flow.state.rows[0].canDelete,false,'Safe Mode disabled must not override failed verification');
  assert.equal(flow.state.rows[0].risk,'blocked','Restoring an ignored row must not count it as ready during an incomplete scan');
  assert.equal(flow.state.rows[0].policyReason,'verification failure','Local settings must preserve the actionable blocking reason');
  assert.equal(flow.state.rows[0].statusLabel,ACP.tr('Unverified'),'Repeated ignore/restore must not claim an unverified row is orphaned');
  const selector = new Intl.PluralRules(definition.tag);
  fixture.counts.forEach((n,i)=>{
    assert.equal(fixture.categories[i], selector.select(n), `${locale}: PHP category ${n}`);
    assert.equal(ACP.pluralCategory(n), selector.select(n), `${locale}: JS category ${n}`);
    const formatted = new Intl.NumberFormat(definition.tag).format(n);
    assert.equal(ACP.formatCount(n), formatted, `${locale}: JS count ${n}`);
    assert.equal(fixture.formattedCounts[i], formatted, `${locale}: PHP count ${n}`);
    assert.equal(fixture.countMessages[i], ACP.plural('{count} items were submitted.', n), `${locale}: PHP/JS rendered count ${n}`);
  });
  // Complete rendered flows cover zero, singular, dual, few, many and teen boundaries.
  for (const n of [0,1,2,3,5,11,21,22,101]) {
    const row = {id:'example',name:'<b>Delete</b>',sourceKind:'filesystem',sourceNames:[],targetPaths:[],canDelete:true,storageKind:'filesystem',risk:'deletable',path:'/mnt/user/Delete'};
    const operation = flow.buildOperationContext('delete', [row]);
    const button = flow.buildActionConfirmButtonText(operation,n);
    assert.equal(button, ACP.plural('Delete {count} folders',n));
    assert.equal(flow.buildActionConfirmButtonText(flow.buildOperationContext('delete',[{storageKind:'zfs'}]),n),ACP.plural('Destroy {count} datasets',n));
    assert.equal(flow.buildActionConfirmButtonText(flow.buildOperationContext('delete',[row,{storageKind:'zfs'}]),n),ACP.plural('Delete {count} items',n));
    assert.equal(flow.buildActionConfirmButtonText(flow.buildOperationContext('quarantine',[row]),n),ACP.plural('Move {count} folders to quarantine',n));
    const preview = flow.buildOperationPreviewHtml([Object.assign({},row,{path:'/mnt/user/<b>Delete</b>'})],operation,{});
    assert.ok(!preview.includes('<b>Delete</b>') && preview.includes('&lt;b&gt;Delete&lt;/b&gt;'));
    const progress = flow.buildOperationProgressHtml({completedRoots:n,totalRoots:n+1},operation,false);
    assert.ok(progress.includes(ACP.escapeHtml(ACP.plural('Processed {count} folders.',n))));
    assert.equal(flow.buildQuarantineSelectionSummaryText(n), ACP.plural('{count} folders selected',n));
    const conflict = flow.buildRestoreConflictDialogHtml({summary:{ready:n,conflicts:n},conflicts:[]});
    assert.ok(conflict.includes(ACP.escapeHtml(ACP.plural('{count} conflicts found.',n))));
    if (n) assert.ok(conflict.includes(ACP.escapeHtml(ACP.plural('{count} selected folders can still restore normally.',n))));
    const quarantine = ACP.buildQuarantineManagerModalHtml({strings:{},state:{settings:{},quarantine:{summary:{count:n,sizeLabel:'0 B'},entries:[]}}});
    if (n) assert.ok(quarantine.includes(ACP.escapeHtml(ACP.plural('{count} quarantined folders tracked',n))));
    if (locale !== 'en_US') {
      assert.ok(!conflict.includes('conflicts found') && !conflict.includes('still restore normally'));
      assert.ok(!quarantine.includes(' tracked'));
      assert.notEqual(button, `Delete ${n} folders`);
    }
  }
  const history = ACP.buildAuditHistoryModalHtml({strings:{},state:{auditHistory:[{requestedCount:1}]}});
  for (const n of [1,2,5,21,1000]) {
    for (const [key, row] of [['{count} items ready',{canDelete:true}],['{count} items blocked',{risk:'blocked'}],['{count} items ignored',{ignored:true}]]) {
      const badges = flow.buildSectionMetaHtml(Array.from({length:n}, () => row));
      assert.ok(badges.includes(ACP.escapeHtml(ACP.plural(key,n))), `${locale}: section badge ${key} ${n}`);
    }
    const entries = [{requestedCount:1000,pathCount:n+1,pathsPreview:[{path:'/literal/1000',status:'deleted'}],summary:{deleted:1000}}];
    const html = ACP.buildAuditHistoryModalHtml({strings:{},state:{auditHistory:entries}});
    assert.ok(html.includes(ACP.escapeHtml(ACP.plural('{count} more paths',n))));
    assert.ok(html.includes(ACP.escapeHtml(ACP.plural('Showing {shown} of {count} history entries.',1,{shown:ACP.formatCount(1)}))));
    assert.ok(html.includes(': '+ACP.escapeHtml(ACP.formatCount(1000))+'</span>'));
    assert.ok(html.includes('/literal/1000'), 'Path digits must remain literal');
    if (locale === 'en_US' && n === 1) {
      assert.ok(html.includes('1 more path</div>') && !html.includes('1 more paths'));
      assert.ok(html.includes('Showing 1 of 1 history entry.'));
    }
  }
  assert.ok(history.includes(ACP.escapeHtml(ACP.plural('{count} items submitted',1))));
  const filteredHistory = ACP.buildAuditHistoryModalHtml({strings:{},state:{auditQuery:'match-only',auditHistory:[{message:'match-only'},{message:'different'}]}});
  assert.ok(filteredHistory.includes(ACP.escapeHtml(ACP.plural('Showing {shown} of {count} history entries.',2,{shown:ACP.formatCount(1)}))), `${locale}: filtered History counts`);
  flow.state.rows = [{id:'example',sourceKind:'filesystem',canDelete:true,risk:'deletable'}];
  assert.equal(flow.applyLocalCandidateState(['example'],'ignore'),true);
  assert.equal(ACP.buildRowReviewExplanation({state:flow.state},flow.state.rows[0]).label,catalog.Ignored);
  const evidenceRow = {name:'Example',sourceNames:['Delete','<b>Example</b>'],targetPaths:['/mnt/user/Delete'],sourceKind:'template',canDelete:true};
  const evidence = ACP.buildRowDetailsModalHtml({state:flow.state},evidenceRow);
  assert.ok(evidence.includes('Delete') && evidence.includes('/mnt/user/Delete'));
  assert.ok(!evidence.includes('<b>Example</b>') && evidence.includes('&lt;b&gt;Example&lt;/b&gt;'));
  const payload = fixture.payload;
  assert.deepEqual(payload.bundle, fixture.original.bundle);
  assert.deepEqual(payload.settings, fixture.original.settings);
  assert.deepEqual(payload.candidate.sourceNames, fixture.original.candidate.sourceNames);
  assert.deepEqual(payload.candidate.targetPaths, fixture.original.candidate.targetPaths);
  assert.ok(payload.candidate.reason.includes('<b>ExampleC</b>') && payload.candidate.reason.includes('/mnt/user/Delete'));
  assert.ok(!payload.candidate.reason.includes('tracked container paths') && !payload.candidate.reason.includes('+2 more'));
  const tools = ACP.buildToolsModalHtml({state:{fixtureTools:{status:{zfsNote:payload.zfsNote,rootMessage:payload.rootMessage}}},strings:{}});
  assert.ok(tools.includes(ACP.escapeHtml(payload.zfsNote)));
  assert.ok(tools.includes(ACP.escapeHtml(payload.rootMessage)));
  assert.equal(payload.rootReasonCode,'unsafe_symlink','Fixture reason codes must remain stable across languages');
  const templateHtml = ACP.buildTemplateManagerHtml({status:{templates:[{id:'one',name:'<img src=x>',filename:'private.xml'}],backups:[{id:'backup',name:'Saved',filename:'saved.xml',canRestore:false}]}});
  assert.ok(templateHtml.includes(ACP.escapeHtml(ACP.tr('Archive template'))) && !templateHtml.includes('<img src=x>'));
  assert.ok(templateHtml.includes('data-action="restore-template"') && templateHtml.includes(' disabled'));
  assert.ok(templateHtml.includes(ACP.escapeHtml(ACP.tr('Template already exists'))));
  const mountHtml = ACP.buildMountEvidenceHtml([{name:'<b>PrivateApp</b>',paths:['/mnt/user/My App']}]);
  assert.ok(mountHtml.includes('<summary>') && !mountHtml.includes('<b>PrivateApp</b>'));
  assert.ok(mountHtml.includes('/mnt/user/My App') && mountHtml.includes(ACP.escapeHtml(ACP.tr('Docker path mappings'))));
  const broadHtml = ACP.buildMountEvidenceHtml([{name:'<b>Viewer</b>',paths:['/mnt/user']}],true);
  assert.ok(broadHtml.includes(ACP.escapeHtml(ACP.tr('Broad container access'))) && !broadHtml.includes('<b>Viewer</b>'));
  assert.ok(broadHtml.includes(ACP.escapeHtml(ACP.tr('These containers can access this folder through a mount above the appdata source. This does not establish ownership and does not block cleanup.'))));
  // Render the same guidance in every locale, using machine evidence rather
  // than matching translated error prose. Presentation must not mutate safety.
  const mountEvidence = [{name:'<img src=x onerror=alert(1)>',paths:['/mnt/user/appdata/<b>Example</b>']}];
  const base = {id:'guidance',name:'Example',sourceKind:'filesystem',path:'/mnt/user/appdata/Example',canDelete:true};
  const guidanceCases = [
    [{...base}, true, 'Ready'],
    [{...base,broadMountEvidence:mountEvidence}, true, 'Ready'],
    [{...base,canDelete:false,risk:'blocked',securityLockReason:'literal reason',mountEvidence}, true, 'Protected'],
    [{...base,canDelete:false,risk:'blocked',scanVerificationLocked:true,policyReason:'literal verification reason',mountEvidence}, true, 'Verification incomplete'],
    [{...base,canDelete:false,risk:'blocked',securityLockReason:'literal reason',securityReasonCode:'symlink'}, true, 'Protected'],
    [{...base,canDelete:false,risk:'blocked',securityReasonCode:'root_path'}, true, 'Protected'],
    [{...base,canDelete:false,risk:'blocked',securityReasonCode:'unsafe_path'}, true, 'Protected'],
    [{...base,canDelete:false,risk:'blocked'}, true, 'Protected'],
    [{...base,canDelete:false,storageKind:'zfs',policyLocked:true,policyReasonCode:'permanent_delete'}, false, 'Requires permanent delete'],
    [{...base,storageKind:'zfs'}, true, 'Ready'],
    [{...base,canDelete:false,risk:'blocked',ignored:true,mountEvidence}, true, 'Ignored'],
    [{...base,canDelete:false}, true, 'Blocked']
  ];
  for (const [row, enablePermanentDelete, label] of guidanceCases) {
    const before = JSON.stringify(row);
    const ctx = {strings:{},state:{settings:{enablePermanentDelete}}};
    const explanation = ACP.buildRowReviewExplanation(ctx,row);
    const html = ACP.buildRowDetailsModalHtml(ctx,row);
    assert.equal(explanation.label,ACP.tr(label),`${locale}: evidence-specific status ${label}`);
    assert.ok(html.includes(ACP.escapeHtml(explanation.label)) && html.includes(ACP.escapeHtml(explanation.how)),`${locale}: Details shares status and next step`);
    assert.ok(html.includes(ACP.escapeHtml(ACP.tr('What to check next'))));
    assert.equal(JSON.stringify(row),before,'Presentation must leave server eligibility and original evidence unchanged');
    assert.ok(!html.includes('<img src=x') && !html.includes('<b>Example</b>'),'All mount evidence must be escaped');
    if (row.scanVerificationLocked) {
      assert.equal(explanation.why,row.policyReason,'Incomplete verification takes precedence over mount advice');
      assert.ok(!explanation.how.includes(ACP.tr('Disable Safe Mode')));
    }
    if (row.mountEvidence) {
      assert.ok(/<details[^>]*data-detail-section="specific_mounts"[^>]* open>/.test(html),'Specific evidence is visible immediately in Details');
      if (!row.scanVerificationLocked && !row.ignored) {
        assert.ok(explanation.how.includes(catalog['Docker path mappings']),`${locale}: guidance uses the exact localized section name`);
      }
    }
    if (row.ignored) {
      assert.ok(html.includes(ACP.escapeHtml(ACP.tr('Stop ignoring'))));
      assert.ok(!html.includes('data-action="row-detail-select"'));
    }
    if (label === 'Protected' || label === 'Verification incomplete' || label === 'Requires permanent delete' || label === 'Blocked') {
      assert.ok(!html.includes('data-action="row-detail-select"'),'Unavailable items must not offer selection');
    }
    if (locale !== 'en_US') assert.notEqual(explanation.label,label,`${locale}: status translated`);
  }
  assert.ok(!mountHtml.includes(' open>'),'Compact row disclosures remain collapsed');
  assert.equal(ACP.formatOperationResultStatus({},'blocked').label,ACP.tr('Blocked'));
  if (locale !== 'en_US') {
    for (const key of ['scanWarningMessage','reason','zfsNote','storageLabel','rootMessage']) assert.notEqual(payload[key],fixture.original[key],`${locale}: ${key}`);
    assert.ok(!payload.scanWarningMessage.includes('Filesystem discovery') && !payload.scanWarningMessage.includes('Scan results loaded'));
    assert.ok(!payload.history.message.includes('folders were deleted') && !payload.history.message.includes('items were submitted'));
    assert.ok(!fixture.legacyImpact.includes('Recursive destroy'));
    assert.equal(fixture.oldImpact, fixture.legacyImpact, 'Legacy stored impact uses current complete messages');
    for (const timer of fixture.purgeTimers) assert.ok(!/Purges in|Timer expires in/.test(timer), `${locale}: purge countdown`);
  }
  assert.deepEqual(fixture.purgeTimers, [
    ACP.tr('Timer expires in under one minute'),
    ACP.plural('Timer expires in {count} minutes',1), ACP.plural('Timer expires in {count} minutes',2),
    ACP.plural('Timer expires in {count} hours',1), ACP.plural('Timer expires in {count} hours',2),
    ACP.plural('Timer expires in {count} days',1), ACP.plural('Timer expires in {count} days',21)
  ], `${locale}: PHP and browser timer labels must agree`);
  if (locale === 'pl_PL') assert.equal(flow.buildActionConfirmButtonText(flow.buildOperationContext('delete',[{storageKind:'filesystem'}]),1),'Usuń 1 folder');
  if (locale === 'de_DE') assert.equal(flow.buildActionConfirmButtonText(flow.buildOperationContext('quarantine',[exampleFolder]),1),'1 Ordner in die Quarantäne verschieben');
  if (locale === 'ja_JA') assert.equal(ACP.plural('Delete {count} folders',2),'2 個のフォルダーを削除');
  if (locale === 'ar_AR') assert.equal(ACP.plural('{count} snapshots',2),'لقطتان');
  assert.equal(fixture.snapshotImpact, ACP.plural('Destroy will also remove {count} snapshots.',2));
  if (locale === 'ar_AR') {
    assert.equal(fixture.purgeTimers[2],'ينتهي المؤقت بعد دقيقتين');
    assert.equal(fixture.purgeTimers[4],'ينتهي المؤقت بعد ساعتين');
  }
  if (locale === 'ga_IE') {
    assert.ok(fixture.purgeTimers.every(timer=>!timer.includes('Purges')));
    assert.equal(fixture.snapshotImpact,'Bainfear na seatanna ZFS freisin. Líon na seatanna: 2.');
  }
  if (locale === 'zh_TW') {
    assert.equal(fixture.purgeTimers[2],'計時器將在 2 分鐘後到期');
    assert.equal(fixture.purgeTimers[4],'計時器將在 2 小時後到期');
    assert.ok(payload.scanWarningMessage.includes('顯示部分結果'));
    assert.ok(!/[显缩应项钟时]/u.test(payload.scanWarningMessage));
  }
  if (locale === 'en_US') assert.equal(ACP.plural('{count} items submitted',1),'1 item submitted');
}
assert.deepEqual(cases.ru_RU.snapshots,['1 снимок','2 снимка','5 снимков','21 снимок']);
console.log('i18n_flows: all 42 locales; PHP/JS CLDR parity, confirmation, conflicts, selection, quarantine, ignore, Tools, warnings, history and literal data passed.');
