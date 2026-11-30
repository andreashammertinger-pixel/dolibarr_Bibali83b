<?php
/* Copyright (C) 2026 Green Villa and Apartment Resorts d.o.o. — GPL v3+ */
/** Einstellungen moj-eRačun: Zugangsdaten, Startdatum, Verhalten beim Import, Verbindungstest */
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
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
dol_include_once('/mojeracun/lib/mojeracun.lib.php');
dol_include_once('/mojeracun/class/mojeracunimport.class.php');

$langs->loadLangs(array('admin', 'bills', 'mojeracun@mojeracun'));
if (!$user->admin) {
	accessforbidden();
}
$action = GETPOST('action', 'aZ09');
$form = new Form($db);

if ($action === 'save') {
	$ent = $conf->entity;
	dolibarr_set_const($db, 'MOJERACUN_USERNAME', trim(GETPOST('MOJERACUN_USERNAME', 'alphanohtml')), 'chaine', 0, '', $ent);
	$pw = GETPOST('MOJERACUN_PASSWORD', 'none');
	if ($pw !== '' && $pw !== '********') {
		dolibarr_set_const($db, 'MOJERACUN_PASSWORD', $pw, 'chaine', 0, '', $ent); // wird von Dolibarr verschlüsselt gespeichert (Name endet auf _PASSWORD)
	}
	$oib = preg_replace('/\D/', '', GETPOST('MOJERACUN_COMPANYID', 'alphanohtml'));
	dolibarr_set_const($db, 'MOJERACUN_COMPANYID', $oib, 'chaine', 0, '', $ent);
	dolibarr_set_const($db, 'MOJERACUN_COMPANYBU', trim(GETPOST('MOJERACUN_COMPANYBU', 'alphanohtml')), 'chaine', 0, '', $ent);
	dolibarr_set_const($db, 'MOJERACUN_SOFTWAREID', trim(GETPOST('MOJERACUN_SOFTWAREID', 'alphanohtml')), 'chaine', 0, '', $ent);
	dolibarr_set_const($db, 'MOJERACUN_DEMO', GETPOSTINT('MOJERACUN_DEMO') ? '1' : '0', 'chaine', 0, '', $ent);
	$sd = dol_mktime(0, 0, 0, GETPOSTINT('startmonth'), GETPOSTINT('startday'), GETPOSTINT('startyear'));
	if ($sd) {
		$old = getDolGlobalString('MOJERACUN_START_DATE');
		$new = dol_print_date($sd, '%Y-%m-%d');
		dolibarr_set_const($db, 'MOJERACUN_START_DATE', $new, 'chaine', 0, '', $ent);
		if ($old !== '' && $new < $old) {
			dolibarr_del_const($db, 'MOJERACUN_LAST_SYNC', $ent); // früheres Startdatum: beim nächsten Lauf ab dort abfragen
		}
	}
	$fh = GETPOSTINT('MOJERACUN_FETCH_HOUR');
	dolibarr_set_const($db, 'MOJERACUN_FETCH_HOUR', (string) max(-1, min(23, $fh)), 'chaine', 0, '', $ent);
	dolibarr_del_const($db, 'MOJERACUN_LAST_AUTO_DAY', $ent); // neue Uhrzeit gilt schon heute
	dolibarr_set_const($db, 'MOJERACUN_NOTIFY_IMPORT', GETPOSTINT('MOJERACUN_NOTIFY_IMPORT') ? '1' : '0', 'chaine', 0, '', $ent);
	dolibarr_set_const($db, 'MOJERACUN_CREATE_SUPPLIER', GETPOSTINT('MOJERACUN_CREATE_SUPPLIER') ? '1' : '0', 'chaine', 0, '', $ent);
	dolibarr_set_const($db, 'MOJERACUN_AUTO_VALIDATE', GETPOSTINT('MOJERACUN_AUTO_VALIDATE') ? '1' : '0', 'chaine', 0, '', $ent);
	dolibarr_set_const($db, 'MOJERACUN_DEFAULT_PROJECT', max(0, GETPOSTINT('MOJERACUN_DEFAULT_PROJECT')), 'chaine', 0, '', $ent);
	setEventMessages($langs->trans('SetupSaved'), null);
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

if ($action === 'test') {
	if (!MojEracunImport::isConfigured()) {
		setEventMessages($langs->trans('MerNotConfigured'), null, 'errors');
	} else {
		$imp = new MojEracunImport($db);
		$api = $imp->client();
		if (!$api->ping()) {
			setEventMessages($langs->trans('MerTestPingFailed', $api->error), null, 'errors');
		} else {
			$list = $api->queryInbox(dol_print_date(dol_time_plus_duree(dol_now(), -30, 'd'), '%Y-%m-%d'), dol_print_date(dol_time_plus_duree(dol_now(), 1, 'd'), '%Y-%m-%d'));
			if ($list === null) {
				setEventMessages($langs->trans('MerTestLoginFailed', $api->error), null, 'errors');
			} else {
				setEventMessages($langs->trans('MerTestOk', count($list)), null);
			}
		}
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

$title = $langs->trans('MerSetupPage');
llxHeader('', $title, mojeracunHelpUrl('eracun/'), '', 0, 0, '', '', '', 'mod-mojeracun page-admin');
$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($title, $linkback, 'title_setup');
print dol_get_fiche_head(mojeracunAdminPrepareHead(), 'settings', '', -1, '');

print '<span class="opacitymedium">'.$langs->trans('MerSetupIntro').'</span><br><br>';

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('MerAccess').'</td><td></td></tr>';
$oib = getDolGlobalString('MOJERACUN_COMPANYID', mojeracunOwnOib());
$rows = array(
	array('MOJERACUN_USERNAME', 'MerUsername', '<input class="minwidth300" name="MOJERACUN_USERNAME" autocomplete="off" value="'.dol_escape_htmltag(getDolGlobalString('MOJERACUN_USERNAME')).'">'),
	array('MOJERACUN_PASSWORD', 'MerPassword', '<input class="minwidth300" type="password" name="MOJERACUN_PASSWORD" autocomplete="new-password" value="'.(getDolGlobalString('MOJERACUN_PASSWORD') !== '' ? '********' : '').'">'),
	array('MOJERACUN_COMPANYID', 'MerCompanyId', '<input class="width150" name="MOJERACUN_COMPANYID" value="'.dol_escape_htmltag($oib).'">'),
	array('MOJERACUN_COMPANYBU', 'MerCompanyBu', '<input class="width150" name="MOJERACUN_COMPANYBU" value="'.dol_escape_htmltag(getDolGlobalString('MOJERACUN_COMPANYBU')).'">'),
	array('MOJERACUN_SOFTWAREID', 'MerSoftwareId', '<input class="minwidth200" name="MOJERACUN_SOFTWAREID" value="'.dol_escape_htmltag(getDolGlobalString('MOJERACUN_SOFTWAREID')).'">'),
	array('MOJERACUN_DEMO', 'MerDemo', $form->selectyesno('MOJERACUN_DEMO', getDolGlobalInt('MOJERACUN_DEMO'), 1)),
);
foreach ($rows as $r) {
	print '<tr class="oddeven"><td class="titlefieldcreate">'.$form->textwithpicto($langs->trans($r[1]), $langs->trans($r[1].'Help')).'</td><td>'.$r[2].'</td></tr>';
}
print '<tr class="liste_titre"><td>'.$langs->trans('MerImport').'</td><td></td></tr>';
$sd = getDolGlobalString('MOJERACUN_START_DATE');
$sdts = $sd !== '' ? dol_stringtotime($sd.' 00:00:00', 0) : dol_get_first_day((int) dol_print_date(dol_now(), '%Y'), (int) dol_print_date(dol_now(), '%m'));
print '<tr class="oddeven"><td>'.$form->textwithpicto($langs->trans('MerStartDate'), $langs->trans('MerStartDateHelp')).'</td><td>'.$form->selectDate($sdts, 'start', 0, 0, 0, '', 1, 0).'</td></tr>';
print '<tr class="oddeven"><td>'.$form->textwithpicto($langs->trans('MerCreateSupplier'), $langs->trans('MerCreateSupplierHelp')).'</td><td>'.$form->selectyesno('MOJERACUN_CREATE_SUPPLIER', getDolGlobalInt('MOJERACUN_CREATE_SUPPLIER', 1), 1).'</td></tr>';
print '<tr class="oddeven"><td>'.$form->textwithpicto($langs->trans('MerDefaultProject'), $langs->trans('MerDefaultProjectHelp')).'</td><td>';
if (isModEnabled('project')) {
	$fp = new FormProjets($db);
	print $fp->select_projects(-1, getDolGlobalInt('MOJERACUN_DEFAULT_PROJECT'), 'MOJERACUN_DEFAULT_PROJECT', 0, 0, 1, 0, 0, 0, 0, '', 1, 0, 'minwidth300');
} else {
	print '<span class="opacitymedium">'.$langs->trans('ModuleDisabled').'</span>';
}
print '</td></tr>';
print '<tr class="oddeven"><td>'.$form->textwithpicto($langs->trans('MerAutoValidate'), $langs->trans('MerAutoValidateHelp')).'</td><td>'.$form->selectyesno('MOJERACUN_AUTO_VALIDATE', getDolGlobalInt('MOJERACUN_AUTO_VALIDATE'), 1).'</td></tr>';
print '<tr class="oddeven"><td>'.$form->textwithpicto($langs->trans('MerNotifyImport'), $langs->trans('MerNotifyImportHelp')).'</td><td>'.$form->selectyesno('MOJERACUN_NOTIFY_IMPORT', getDolGlobalInt('MOJERACUN_NOTIFY_IMPORT', 1), 1).'</td></tr>';
$hours = array(-1 => $langs->trans('MerFetchHourly'));
for ($h = 0; $h < 24; $h++) {
	$hours[$h] = $langs->trans('MerFetchDailyAt', sprintf('%02d:00', $h));
}
print '<tr class="oddeven"><td>'.$form->textwithpicto($langs->trans('MerFetchHour'), $langs->trans('MerFetchHourHelp')).'</td><td>'
	.$form->selectarray('MOJERACUN_FETCH_HOUR', $hours, MojEracunImport::fetchHour(), 0, 0, 0, '', 0, 0, 0, '', 'minwidth200')
	.' <span class="opacitymedium">'.$langs->trans('MerServerTime', MojEracunImport::localNow()->format('H:i'), MojEracunImport::localNow()->getTimezone()->getName()).'</span></td></tr>';
$last = getDolGlobalString('MOJERACUN_LAST_SYNC');
print '<tr class="oddeven"><td>'.$langs->trans('MerLastSync').'</td><td>'.($last !== '' ? dol_print_date((int) $last, 'dayhour') : '–').'</td></tr>';
print '</table>';
print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans('Save').'"></div>';
print '</form>';

print '<br><div class="center">';
print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=test&token='.newToken().'">'.$langs->trans('MerTestConnection').'</a>';
print '<a class="butAction" href="'.dol_buildpath('/mojeracun/index.php', 1).'">'.$langs->trans('MerMenuInbox').'</a>';
print '</div>';
print '<br><div class="info">'.$langs->trans('MerCronInfo').'</div>';

print dol_get_fiche_end();
llxFooter();
$db->close();
