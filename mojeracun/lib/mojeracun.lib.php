<?php
/* Copyright (C) 2026 Green Villa and Apartment Resorts d.o.o. — GPL v3+ */

/**
 * \file    mojeracun/lib/mojeracun.lib.php
 * \brief   Hilfsfunktionen Modul moj-eRačun
 */

/**
 * Reiter der Einstellungsseite.
 *
 * @return array
 */
function mojeracunAdminPrepareHead()
{
	global $langs;
	$h = 0;
	$head = array();
	$head[$h] = array(dol_buildpath('/mojeracun/admin/setup.php', 1), $langs->trans('Settings'), 'settings');
	$h++;
	$head[$h] = array(DOL_URL_ROOT.'/cron/list.php?search_label=MerCronLabel', $langs->trans('CronList'), 'cron');
	$h++;
	return $head;
}

/**
 * OIB der eigenen Firma aus den Firmendaten (Vorschlag für die Einstellung).
 *
 * @return string
 */
function mojeracunOwnOib()
{
	global $mysoc;
	foreach (array($mysoc->idprof1, $mysoc->tva_intra, $mysoc->idprof2) as $v) {
		if (preg_match('/^(?:HR)?(\d{11})$/i', str_replace(' ', '', (string) $v), $m)) {
			return $m[1];
		}
	}
	return '';
}

/**
 * Statusanzeige einer Zeile im Posteingang.
 *
 * @param  string $status
 * @return string HTML
 */
function mojeracunStatusBadge($status)
{
	global $langs;
	$map = array('imported' => 'status4', 'check' => 'status1', 'duplicate' => 'status6', 'skipped' => 'status5', 'error' => 'status8');
	$cls = isset($map[$status]) ? $map[$status] : 'status0';
	return dolGetStatus($langs->trans('MerStatus_'.$status), $langs->trans('MerStatus_'.$status), '', $cls, 1);
}

/**
 * Link zum Handbuch (gleiche Basisadresse wie das Modul Hausverwaltung, falls eingerichtet).
 *
 * @param  string $page
 * @return string
 */
function mojeracunHelpUrl($page = 'eracun/')
{
	global $langs;
	$base = rtrim(getDolGlobalString('HAUSVERWALTUNG_HELP_URL'), '/');
	if ($base === '' || !preg_match('#^https?://#i', $base)) {
		return '';
	}
	$l = substr(is_object($langs) ? $langs->defaultlang : 'de_DE', 0, 2);
	return $base.'/verwaltung/'.($l === 'hr' ? 'hr/' : '').$page;
}
