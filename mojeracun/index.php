<?php
/* Copyright (C) 2026 Green Villa and Apartment Resorts d.o.o. — GPL v3+ */
/** Posteingang moj-eRačun: abgeholte Dokumente, Status, jetzt abholen, erneut versuchen, ignorieren */
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
dol_include_once('/mojeracun/lib/mojeracun.lib.php');
dol_include_once('/mojeracun/class/mojeracunimport.class.php');

$langs->loadLangs(array('bills', 'companies', 'mojeracun@mojeracun'));
if (!$user->hasRight('mojeracun', 'read') || !empty($user->socid)) {
	accessforbidden();
}
$canImport = $user->hasRight('mojeracun', 'import');
$action = GETPOST('action', 'aZ09');
$eid = GETPOSTINT('eid');
$search_status = GETPOST('search_status', 'aZ09');
$limit = GETPOSTINT('limit') ?: 100;

if ($action === 'fetch' && $canImport) {
	$imp = new MojEracunImport($db);
	$n = $imp->run($user, 50);
	setEventMessages($imp->summary(), null, $n < 0 ? 'errors' : 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}
if ($action === 'retry' && $canImport && $eid > 0) {
	$imp = new MojEracunImport($db);
	$row = $imp->getRow($eid);
	$gone = $row && $row->fk_facture_fourn > 0 && !$db->num_rows($db->query("SELECT rowid FROM ".$db->prefix()."facture_fourn WHERE rowid = ".((int) $row->fk_facture_fourn)));
	if ($row && (in_array($row->status, array('error', 'skipped'), true) || $gone)) {
		$db->query("UPDATE ".$db->prefix()."mojeracun_doc SET attempts = 0 WHERE entity = ".((int) $conf->entity)." AND electronic_id = ".((int) $eid));
		$st = $imp->importOne($user, $imp->client(), array('ElectronicId' => $eid));
		$row = $imp->getRow($eid);
		setEventMessages($langs->trans('MerStatus_'.$st).($row && $row->message ? ': '.$row->message : ''), null, $st === 'error' ? 'errors' : 'mesgs');
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}
if ($action === 'ignore' && $canImport && $eid > 0) {
	$db->query("UPDATE ".$db->prefix()."mojeracun_doc SET status = 'skipped', message = CONCAT(COALESCE(message, ''), ' – ".$db->escape($langs->transnoentities('MerIgnoredBy', $user->login))."') WHERE entity = ".((int) $conf->entity)." AND electronic_id = ".((int) $eid)." AND status = 'error'");
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

llxHeader('', $langs->trans('MerMenuInbox'), mojeracunHelpUrl('eracun/'), '', 0, 0, '', '', '', 'mod-mojeracun');

$morehtml = '';
if ($canImport) {
	$morehtml .= dolGetButtonTitle($langs->trans('MerFetchNow'), '', 'fa fa-download', $_SERVER['PHP_SELF'].'?action=fetch&token='.newToken(), '', MojEracunImport::isConfigured());
}
if ($user->admin) {
	$morehtml .= dolGetButtonTitle($langs->trans('Setup'), '', 'fa fa-cog', dol_buildpath('/mojeracun/admin/setup.php', 1));
}
print load_fiche_titre($langs->trans('MerMenuInbox'), $morehtml, 'supplier_invoice');

if (!MojEracunImport::isConfigured()) {
	print '<div class="warning">'.$langs->trans('MerNotConfigured').'</div>';
}
$last = getDolGlobalString('MOJERACUN_LAST_SYNC');
print '<div class="opacitymedium">'.$langs->trans('MerLastSync').': '.($last !== '' ? dol_print_date((int) $last, 'dayhour') : '–')
	.' · '.$langs->trans('MerFetchHour').': '.(MojEracunImport::fetchHour() < 0 ? $langs->trans('MerFetchHourly') : $langs->trans('MerFetchDailyAt', sprintf('%02d:00', MojEracunImport::fetchHour())))
	.' · '.$langs->trans('MerStartDate').': '.dol_escape_htmltag(getDolGlobalString('MOJERACUN_START_DATE', '–')).'</div><br>';

// Zähler je Status
$cnt = array();
$resql = $db->query("SELECT status, COUNT(*) as n FROM ".$db->prefix()."mojeracun_doc WHERE entity = ".((int) $conf->entity)." GROUP BY status");
while ($resql && ($o = $db->fetch_object($resql))) {
	$cnt[$o->status] = (int) $o->n;
}
print '<div class="tabsAction" style="text-align:left">';
print '<a class="'.($search_status === '' ? 'butActionRefused' : 'butAction').'" href="'.$_SERVER['PHP_SELF'].'">'.$langs->trans('All').' ('.array_sum($cnt).')</a>';
foreach (array('check', 'error', 'imported', 'duplicate', 'skipped') as $s) {
	print '<a class="'.($search_status === $s ? 'butActionRefused' : 'butAction').'" href="'.$_SERVER['PHP_SELF'].'?search_status='.$s.'">'.$langs->trans('MerStatus_'.$s).' ('.(isset($cnt[$s]) ? $cnt[$s] : 0).')</a>';
}
print '</div>';

$sql = "SELECT d.*, f.ref as fref, f.fk_statut as fstatus, f.paye as fpaye FROM ".$db->prefix()."mojeracun_doc d"
	." LEFT JOIN ".$db->prefix()."facture_fourn f ON f.rowid = d.fk_facture_fourn"
	." WHERE d.entity = ".((int) $conf->entity);
if ($search_status !== '') {
	$sql .= " AND d.status = '".$db->escape($search_status)."'";
}
$sql .= " ORDER BY d.date_sent DESC, d.rowid DESC".$db->plimit($limit);
$resql = $db->query($sql);

print '<div class="div-table-responsive">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('MerSent').'</td><td>'.$langs->trans('Supplier').'</td><td>'.$langs->trans('MerDocNr').'</td>';
print '<td class="right">'.$langs->trans('AmountTTC').'</td><td>'.$langs->trans('Status').'</td><td>'.$langs->trans('SupplierInvoice').'</td>';
print '<td>'.$langs->trans('Note').'</td><td class="right">ElectronicId</td><td></td></tr>';
$num = 0;
$fstatic = new FactureFournisseur($db);
$sstatic = new Societe($db);
while ($resql && ($o = $db->fetch_object($resql))) {
	$num++;
	print '<tr class="oddeven">';
	print '<td class="nowraponall">'.dol_print_date($db->jdate($o->date_sent), 'dayhour').'</td>';
	print '<td class="tdoverflowmax250">';
	if ($o->fk_soc > 0 && $sstatic->fetch($o->fk_soc) > 0) {
		print $sstatic->getNomUrl(1, 'supplier');
	} else {
		print dol_escape_htmltag($o->sender_name);
	}
	print ' <span class="opacitymedium small">'.dol_escape_htmltag($o->sender_oib).'</span></td>';
	print '<td class="nowraponall">'.dol_escape_htmltag($o->document_nr).'</td>';
	print '<td class="right nowraponall">'.($o->amount !== null ? price($o->amount, 0, $langs, 1, -1, -1, $conf->currency) : '').'</td>';
	print '<td class="nowraponall">'.mojeracunStatusBadge($o->status).'</td>';
	print '<td class="nowraponall">';
	if ($o->fk_facture_fourn > 0 && $o->fref === null) {
		print '<span class="opacitymedium">'.$langs->trans('MerInvoiceDeleted').'</span>';
	} elseif ($o->fk_facture_fourn > 0) {
		$fstatic->id = $o->fk_facture_fourn;
		$fstatic->ref = $o->fref;
		$fstatic->statut = $fstatic->status = $o->fstatus;
		$fstatic->paye = $o->fpaye;
		print $fstatic->getNomUrl(1).' '.$fstatic->getLibStatut(3);
	}
	print '</td>';
	print '<td class="small">'.dol_escape_htmltag($o->message).'</td>';
	print '<td class="right opacitymedium">'.((int) $o->electronic_id).'</td>';
	print '<td class="nowraponall right">';
	if ($canImport && (in_array($o->status, array('error', 'skipped'), true) || ($o->fk_facture_fourn > 0 && $o->fref === null))) {
		print '<a class="reposition" href="'.$_SERVER['PHP_SELF'].'?action=retry&eid='.((int) $o->electronic_id).'&token='.newToken().'" title="'.dol_escape_htmltag($langs->trans('MerRetry')).'">'.img_picto($langs->trans('MerRetry'), 'refresh').'</a> ';
	}
	if ($canImport && $o->status === 'error') {
		print '<a class="reposition" href="'.$_SERVER['PHP_SELF'].'?action=ignore&eid='.((int) $o->electronic_id).'&token='.newToken().'" title="'.dol_escape_htmltag($langs->trans('MerIgnore')).'">'.img_picto($langs->trans('MerIgnore'), 'close_title').'</a>';
	}
	print '</td></tr>';
}
if (!$num) {
	print '<tr class="oddeven"><td colspan="9"><span class="opacitymedium">'.$langs->trans('MerNoDocs').'</span></td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
