<?php
/* Copyright (C) 2026 Green Villa and Apartment Resorts d.o.o.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mojeracun/class/mojeracunimport.class.php
 * \brief   Holt neue Dokumente aus dem Posteingang von moj-eRačun und legt sie als Lieferantenrechnung (Entwurf) an,
 *          mit PDF und XML als Anhang (Dateiname beginnt mit dem Rechnungsdatum).
 */
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/companybankaccount.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
dol_include_once('/mojeracun/class/mojeracunclient.class.php');
dol_include_once('/mojeracun/class/mojeracunubl.class.php');

class MojEracunImport
{
	/** @var DoliDB */
	public $db;
	/** @var string Meldung für die Liste der geplanten Aufgaben */
	public $output = '';
	/** @var string */
	public $error = '';
	/** @var string[] */
	public $errors = array();
	/** @var array Zähler des letzten Laufs */
	public $stats = array();
	/** @var string abweichende API-Adresse (nur Tests) */
	public $baseUrl = '';

	/** Status in der Tabelle llx_mojeracun_doc */
	const ST_IMPORTED = 'imported';   // Entwurf angelegt, Summen stimmen
	const ST_CHECK = 'check';         // angelegt, bitte prüfen (Hinweis in message)
	const ST_DUPLICATE = 'duplicate'; // Rechnung war schon vorhanden, Dateien angehängt
	const ST_SKIPPED = 'skipped';     // kein Rechnungsdokument bzw. manuell ignoriert
	const ST_ERROR = 'error';         // Fehler, wird beim nächsten Lauf erneut versucht

	const MAX_ATTEMPTS = 5;

	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Einstellungen vollständig?
	 *
	 * @return bool
	 */
	public static function isConfigured()
	{
		return getDolGlobalString('MOJERACUN_USERNAME') !== '' && getDolGlobalString('MOJERACUN_PASSWORD') !== ''
			&& getDolGlobalString('MOJERACUN_COMPANYID') !== '' && getDolGlobalString('MOJERACUN_SOFTWAREID') !== '';
	}

	/**
	 * API-Client mit den Einstellungen der aktuellen Firma.
	 *
	 * @return MojEracunClient
	 */
	public function client()
	{
		return new MojEracunClient(getDolGlobalString('MOJERACUN_USERNAME'), getDolGlobalString('MOJERACUN_PASSWORD'),
			getDolGlobalString('MOJERACUN_COMPANYID'), getDolGlobalString('MOJERACUN_SOFTWAREID'), getDolGlobalString('MOJERACUN_COMPANYBU'),
			getDolGlobalInt('MOJERACUN_DEMO') > 0, $this->baseUrl !== '' ? $this->baseUrl : getDolGlobalString('MOJERACUN_API_URL')); // MOJERACUN_API_URL: versteckte Einstellung, abweichende Adresse
	}

	/**
	 * Geplante Aufgabe (Modul „Geplante Aufgaben“): Posteingang abholen.
	 *
	 * @return int 0 = ok, sonst Fehler
	 */
	public function cronFetch()
	{
		global $user, $langs;
		$langs->load('mojeracun@mojeracun');
		if (!isModEnabled('mojeracun')) {
			$this->output = 'Modul nicht aktiv';
			return 0;
		}
		if (!self::isConfigured()) {
			$this->output = $langs->transnoentities('MerNotConfigured');
			return 0;
		}
		// Abholzeit: täglich ab einer Uhrzeit (Ortszeit des Servers, Standard 6:00) oder stündlich (-1).
		// Der Job läuft stündlich und prüft selbst – so bleibt die Uhrzeit auch bei Sommer-/Winterzeit gleich,
		// und ein ausgefallener Lauf wird zur nächsten Stunde nachgeholt.
		$hour = self::fetchHour();
		$local = self::localNow();
		$today = $local->format('Y-m-d');
		if ($hour >= 0) {
			if ((int) $local->format('G') < $hour) {
				$this->output = $langs->transnoentities('MerCronWait', sprintf('%02d:00', $hour));
				return 0;
			}
			if (getDolGlobalString('MOJERACUN_LAST_AUTO_DAY') === $today) {
				$this->output = $langs->transnoentities('MerCronDoneToday');
				return 0;
			}
		}
		$res = $this->run($user, 200);
		$this->output = $this->summary();
		if ($res >= 0 && $hour >= 0) {
			dolibarr_set_const($this->db, 'MOJERACUN_LAST_AUTO_DAY', $today, 'chaine', 0, '', $GLOBALS['conf']->entity);
		}
		return $res < 0 ? 1 : 0;
	}

	/**
	 * Aktuelle Ortszeit für die Abholzeit (kroatische Zeit; versteckte Einstellung MOJERACUN_TIMEZONE).
	 *
	 * @return DateTime
	 */
	public static function localNow()
	{
		try {
			$tz = new DateTimeZone(getDolGlobalString('MOJERACUN_TIMEZONE', 'Europe/Zagreb'));
		} catch (Exception $e) {
			$tz = new DateTimeZone('Europe/Zagreb');
		}
		return new DateTime('now', $tz);
	}

	/**
	 * Eingestellte Abholzeit.
	 *
	 * @return int Stunde 0–23 (täglich ab dieser Stunde) oder -1 (stündlich)
	 */
	public static function fetchHour()
	{
		$h = getDolGlobalString('MOJERACUN_FETCH_HOUR', '6');
		return ($h === '' || !is_numeric($h)) ? 6 : max(-1, min(23, (int) $h));
	}

	/**
	 * Abholen: Posteingang abfragen, neue Dokumente importieren, Fehler erneut versuchen.
	 *
	 * @param  User $user
	 * @param  int  $limit max. Anzahl Dokumente in diesem Lauf (0 = alle)
	 * @return int  Anzahl verarbeiteter Dokumente, <0 bei Fehler der Abfrage
	 */
	public function run($user, $limit = 0)
	{
		global $conf;
		$this->stats = array('found' => 0, 'new' => 0, self::ST_IMPORTED => 0, self::ST_CHECK => 0, self::ST_DUPLICATE => 0, self::ST_SKIPPED => 0, self::ST_ERROR => 0, 'left' => 0);
		$this->error = '';
		if (!self::isConfigured()) {
			$this->error = 'MerNotConfigured';
			return -1;
		}
		$api = $this->client();

		// Zeitraum: ab letzter erfolgreicher Abfrage (7 Tage Überlappung) bzw. ab Startdatum
		$start = getDolGlobalString('MOJERACUN_START_DATE', dol_print_date(dol_now(), '%Y-%m-01'));
		$last = getDolGlobalString('MOJERACUN_LAST_SYNC');
		$fromTs = dol_stringtotime($start.' 00:00:00', 0);
		if ($last !== '') {
			$fromTs = max($fromTs, (int) $last - 7 * 86400);
		}
		$toTs = dol_now() + 86400;
		$docs = array();
		// Abfrage in 7-Tage-Abschnitten; bei Zeitüberschreitung/Serverfehler den Abschnitt tageweise wiederholen
		// (Empfehlung moj-eRačun: Query-Abfragen bei Timeout mit Filtern eingrenzen)
		for ($a = $fromTs; $a < $toTs; $a += 7 * 86400) {
			$b = min($a + 7 * 86400, $toTs);
			$list = $this->queryRange($api, $a, $b);
			if ($list === null && ($api->httpCode === 0 || $api->httpCode >= 500) && $b - $a > 86400) {
				$list = array();
				for ($c = $a; $c < $b; $c += 86400) {
					$part = $this->queryRange($api, $c, min($c + 86400, $b));
					if ($part === null) {
						$list = null;
						break;
					}
					$list = array_merge($list, $part);
				}
			}
			if ($list === null) {
				$this->error = $api->error;
				dol_syslog('mojeracun queryInbox: '.$api->error, LOG_ERR);
				return -1;
			}
			foreach ($list as $d) {
				if (!empty($d['ElectronicId'])) {
					$docs[(int) $d['ElectronicId']] = $d;
				}
			}
		}
		$this->stats['found'] = count($docs);
		dolibarr_set_const($this->db, 'MOJERACUN_LAST_SYNC', (string) dol_now(), 'chaine', 0, '', $conf->entity);

		// bereits bekannte Dokumente
		$known = array();
		$resql = $this->db->query("SELECT electronic_id, status, attempts FROM ".$this->db->prefix()."mojeracun_doc WHERE entity = ".((int) $conf->entity));
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$known[(int) $o->electronic_id] = $o;
		}
		$todo = array();
		foreach ($docs as $eid => $d) {
			if (!isset($known[$eid])) {
				$todo[$eid] = $d;
				$this->stats['new']++;
			} elseif ($known[$eid]->status === self::ST_ERROR && (int) $known[$eid]->attempts < self::MAX_ATTEMPTS) {
				$todo[$eid] = $d;
			}
		}
		// ältere Fehler außerhalb des Zeitraums ebenfalls erneut versuchen
		foreach ($known as $eid => $o) {
			if ($o->status === self::ST_ERROR && (int) $o->attempts < self::MAX_ATTEMPTS && !isset($todo[$eid])) {
				$todo[$eid] = array('ElectronicId' => $eid);
			}
		}
		// älteste zuerst (Nummernkreis der Lieferantenrechnungen)
		uasort($todo, function ($x, $y) {
			return strcmp(isset($x['Sent']) ? $x['Sent'] : '', isset($y['Sent']) ? $y['Sent'] : '');
		});
		$n = 0;
		foreach ($todo as $eid => $d) {
			if ($limit > 0 && $n >= $limit) {
				$this->stats['left']++;
				continue;
			}
			$st = $this->importOne($user, $api, $d);
			$this->stats[$st] = (isset($this->stats[$st]) ? $this->stats[$st] : 0) + 1;
			$n++;
		}
		return $n;
	}

	/**
	 * Posteingang für einen Zeitraum abfragen.
	 *
	 * @return array|null
	 */
	private function queryRange($api, $from, $to)
	{
		return $api->queryInbox(dol_print_date($from, '%Y-%m-%dT%H:%M:%S', 'gmt'), dol_print_date($to, '%Y-%m-%dT%H:%M:%S', 'gmt'));
	}

	/**
	 * Kurztext zum letzten Lauf.
	 *
	 * @return string
	 */
	public function summary()
	{
		global $langs;
		$langs->load('mojeracun@mojeracun');
		if ($this->error !== '') {
			return $langs->transnoentities('MerRunError', $langs->transnoentities($this->error));
		}
		$s = $this->stats;
		return $langs->transnoentities('MerRunSummary', $s['found'], $s['new'], $s[self::ST_IMPORTED])
			.' '.$langs->transnoentities('MerRunSummary2', $s[self::ST_CHECK], $s[self::ST_DUPLICATE], $s[self::ST_SKIPPED], $s[self::ST_ERROR])
			.($s['left'] ? ' '.$langs->transnoentities('MerRunLeft', $s['left']) : '');
	}

	/**
	 * Ein Dokument abholen und als Lieferantenrechnung anlegen.
	 *
	 * @param  User            $user
	 * @param  MojEracunClient $api
	 * @param  array           $meta Zeile aus queryInbox
	 * @return string          Status
	 */
	public function importOne($user, $api, $meta)
	{
		global $conf;
		$eid = (int) $meta['ElectronicId'];
		$row = $this->getRow($eid);
		$rec = array(
			'electronic_id' => $eid,
			'document_nr' => isset($meta['DocumentNr']) ? $meta['DocumentNr'] : ($row ? $row->document_nr : ''),
			'doc_type_id' => isset($meta['DocumentTypeId']) ? (int) $meta['DocumentTypeId'] : ($row ? (int) $row->doc_type_id : 0),
			'doc_type_name' => isset($meta['DocumentTypeName']) ? $meta['DocumentTypeName'] : ($row ? $row->doc_type_name : ''),
			'sender_oib' => isset($meta['SenderBusinessNumber']) ? $meta['SenderBusinessNumber'] : ($row ? $row->sender_oib : ''),
			'sender_name' => isset($meta['SenderBusinessName']) ? $meta['SenderBusinessName'] : ($row ? $row->sender_name : ''),
			'date_sent' => !empty($meta['Sent']) ? dol_stringtotime(str_replace('T', ' ', substr($meta['Sent'], 0, 19)), 0) : ($row ? $this->db->jdate($row->date_sent) : null),
			'amount' => isset($meta['Amount']) ? (float) $meta['Amount'] : ($row ? $row->amount : null),
			'attempts' => ($row ? (int) $row->attempts : 0) + 1,
		);

		$xml = $api->receive($eid);
		if ($xml === null) {
			return $this->saveRow($rec + array('status' => self::ST_ERROR, 'message' => 'Abholen: '.$api->error));
		}
		$parser = new MojEracunUbl();
		$d = $parser->parse($xml);
		if (!$d) {
			// kein Rechnungsdokument (z. B. Lieferschein, Mahnung): XML im Modulordner ablegen
			$dir = $conf->mojeracun->dir_output.'/'.$eid;
			dol_mkdir($dir);
			$fn = dol_sanitizeFileName(dol_print_date($rec['date_sent'] ?: dol_now(), '%Y-%m-%d').'_'.$rec['sender_name'].'_'.$rec['document_nr']).'.xml';
			file_put_contents($dir.'/'.$fn, $xml);
			$this->notify($api, $eid);
			return $this->saveRow($rec + array('status' => self::ST_SKIPPED, 'files' => $fn, 'message' => $parser->error));
		}
		$rec['document_nr'] = $d['number'];
		if ($d['supplier']['name'] !== '') {
			$rec['sender_name'] = $d['supplier']['name'];
		}
		if ($d['supplier']['oib'] !== '') {
			$rec['sender_oib'] = $d['supplier']['oib'];
		}
		$rec['amount'] = ($d['doctype'] === 'creditnote' ? -1 : 1) * ($d['totals']['payable'] ?: $d['totals']['gross']);

		$this->db->begin();
		$notes = array();
		$socid = $this->findSupplier($d['supplier']);
		if ($socid <= 0) {
			if (!getDolGlobalInt('MOJERACUN_CREATE_SUPPLIER', 1)) {
				$this->db->rollback();
				return $this->saveRow($rec + array('status' => self::ST_ERROR, 'message' => 'Lieferant nicht gefunden (OIB '.$d['supplier']['oib'].')'));
			}
			$socid = $this->createSupplier($user, $d['supplier']);
			if ($socid <= 0) {
				$this->db->rollback();
				return $this->saveRow($rec + array('status' => self::ST_ERROR, 'message' => 'Lieferant anlegen: '.$this->error));
			}
			$notes[] = 'Lieferant neu angelegt'.($this->supplierHint !== '' ? ' – '.$this->supplierHint : '');
		}
		$soc = new Societe($this->db);
		$soc->fetch($socid);
		$own = getDolGlobalString('MOJERACUN_COMPANYID');
		if ($d['customer']['oib'] !== '' && $own !== '' && $d['customer']['oib'] !== $own) {
			$notes[] = 'Rechnung ist an OIB '.$d['customer']['oib'].' adressiert ('.$d['customer']['name'].')';
		}

		// schon vorhanden (z. B. früher von Hand erfasst)? Dann nur Dateien anhängen
		$exist = $this->findInvoice($socid, $d['number'], $d);
		if ($exist) {
			$files = $this->storeFiles($exist, $d, $xml, $soc);
			$this->db->commit();
			$this->notify($api, $eid);
			return $this->saveRow($rec + array('status' => self::ST_DUPLICATE, 'fk_facture_fourn' => $exist->id, 'fk_soc' => $socid,
				'files' => implode("\n", $files), 'message' => 'Rechnung war bereits vorhanden: '.$exist->ref.' – eRačun-Dateien angehängt'));
		}

		$inv = $this->buildInvoice($user, $d, $socid, $rec, $notes);
		if (!$inv) {
			$this->db->rollback();
			return $this->saveRow($rec + array('status' => self::ST_ERROR, 'fk_soc' => $socid, 'message' => 'Rechnung anlegen: '.$this->error));
		}
		$files = $this->storeFiles($inv, $d, $xml, $soc);
		if (!array_filter($files, function ($f) {
			return preg_match('/\.pdf$/i', $f);
		})) {
			$notes[] = 'kein PDF im eRačun enthalten';
		}
		$status = $notes ? self::ST_CHECK : self::ST_IMPORTED;
		if ($status === self::ST_IMPORTED && getDolGlobalInt('MOJERACUN_AUTO_VALIDATE')) {
			if ($inv->validate($user) < 0) {
				$notes[] = 'Freigabe nicht möglich: '.$inv->error;
				$status = self::ST_CHECK;
			}
		}
		$this->db->commit();
		$this->notify($api, $eid);
		return $this->saveRow($rec + array('status' => $status, 'fk_facture_fourn' => $inv->id, 'fk_soc' => $socid,
			'files' => implode("\n", $files), 'message' => implode('; ', $notes)));
	}

	/**
	 * Lieferantenrechnung (Entwurf) aus den eRačun-Daten.
	 *
	 * @return FactureFournisseur|null
	 */
	private function buildInvoice($user, $d, $socid, $rec, &$notes)
	{
		global $langs;
		$credit = ($d['doctype'] === 'creditnote' || $d['totals']['gross'] < 0);
		// Gutschrift als CreditNote: Beträge im XML positiv → in Dolibarr negativ
		$sign = ($d['doctype'] === 'creditnote') ? -1 : 1;

		$inv = new FactureFournisseur($this->db);
		$inv->socid = $socid;
		$inv->ref_supplier = dol_trunc($d['number'], 180, 'right', 'UTF-8', 1);
		$inv->type = $credit ? FactureFournisseur::TYPE_CREDIT_NOTE : ($d['typecode'] === '386' ? FactureFournisseur::TYPE_DEPOSIT : FactureFournisseur::TYPE_STANDARD);
		$inv->date = $d['issue_date'] !== '' ? dol_stringtotime($d['issue_date'].' 12:00:00', 0) : dol_now();
		if ($d['due_date'] !== '') {
			$inv->date_echeance = dol_stringtotime($d['due_date'].' 12:00:00', 0);
		}
		$firstLine = isset($d['lines'][0]) ? $d['lines'][0]['desc'] : '';
		$inv->label = dol_trunc($firstLine, 250, 'right', 'UTF-8', 1);
		$inv->libelle = $inv->label;
		$inv->vat_reverse_charge = $d['reverse_charge'] ? 1 : 0;
		if (getDolGlobalInt('MOJERACUN_DEFAULT_PROJECT') > 0) {
			$inv->fk_project = getDolGlobalInt('MOJERACUN_DEFAULT_PROJECT');
		}
		if (in_array($d['payment_means_code'], array('30', '31', '42', '58', '59'), true)) {
			$inv->mode_reglement_id = dol_getIdFromCode($this->db, 'VIR', 'c_paiement', 'code', 'id', 1);
		}
		if ($d['currency'] !== '' && $d['currency'] !== $GLOBALS['conf']->currency) {
			$notes[] = 'Währung '.$d['currency'].' (Beträge ohne Umrechnung übernommen)';
		}
		$np = array('Importiert aus moj-eRačun (ElectronicId '.$rec['electronic_id']
			.($rec['date_sent'] ? ', zugestellt '.dol_print_date($rec['date_sent'], 'dayhour') : '').').');
		if ($d['payment_id'] !== '') {
			$np[] = 'Poziv na broj: '.$d['payment_id'];
		}
		if ($d['iban'] !== '') {
			$np[] = 'IBAN: '.$d['iban'];
		}
		if ($d['order_reference'] !== '' || $d['buyer_reference'] !== '') {
			$np[] = 'Referenz: '.trim($d['order_reference'].' '.$d['buyer_reference']);
		}
		if ($d['billing_references']) {
			$np[] = 'Bezieht sich auf Rechnung: '.implode(', ', $d['billing_references']);
		}
		if ($d['period_start'] !== '' || $d['period_end'] !== '') {
			$np[] = 'Leistungszeitraum: '.trim($d['period_start'].' – '.$d['period_end'], ' –');
		}
		foreach ($d['vat'] as $v) {
			if ($v['exemption'] !== '') {
				$np[] = 'MwSt '.$v['category'].': '.$v['exemption'];
			}
		}
		if ($d['note'] !== '') {
			$np[] = 'Hinweis: '.$d['note'];
		}
		$inv->note_private = implode("\n", $np);
		if ($inv->create($user) <= 0) {
			$this->error = $inv->error.' '.implode(' ', (array) $inv->errors);
			return null;
		}

		foreach ($d['lines'] as $l) {
			$desc = $l['desc'].($l['period'] !== '' ? ' ('.$l['period'].')' : '').($l['kpd'] !== '' ? "\nKPD ".$l['kpd'] : '');
			$qty = abs($l['qty']) > 0.0000001 ? $l['qty'] : 1;
			$pu = abs($l['qty']) > 0.0000001 ? $l['unit_price'] : $l['net'];
			if ($sign < 0) {
				$pu = -$pu;
			}
			if ($inv->addline($desc, price2num($pu, 'MU'), $l['vat_rate'], 0, 0, $qty, 0, 0, 0, 0, 0, 0, 'HT', 1) < 0) {
				$this->error = $inv->error;
				return null;
			}
		}
		foreach ($d['charges'] as $c) {
			if ($inv->addline($c['desc'], price2num($sign * $c['amount'], 'MU'), $c['vat_rate'], 0, 0, 1, 0, 0, 0, 0, 0, 0, 'HT', 1) < 0) {
				$this->error = $inv->error;
				return null;
			}
		}
		if (abs($d['totals']['rounding']) > 0.0001) {
			$inv->addline('Zaokruživanje / Rundung lt. eRačun', price2num($sign * $d['totals']['rounding'], 'MT'), 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 'HT', 1);
		}
		$inv->fetch($inv->id);
		$expected = $sign * ($d['totals']['gross'] + $d['totals']['rounding']);
		$diff = round($expected - (float) $inv->total_ttc, 2);
		if (abs($diff) >= 0.01) {
			if (abs($diff) <= 0.05) {
				$inv->addline('Rundungsdifferenz MwSt lt. eRačun', $diff, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 'HT', 1);
				$inv->fetch($inv->id);
				$notes[] = 'Rundungsdifferenz '.price($diff).' als eigene Position';
			} else {
				$notes[] = 'Summe weicht ab: Dolibarr '.price($inv->total_ttc).' / eRačun '.price($expected);
			}
		}
		if (abs($d['totals']['prepaid']) > 0.0001) {
			$notes[] = 'Vorauszahlung '.price($d['totals']['prepaid']).' laut eRačun – zu zahlen '.price($d['totals']['payable']);
		}
		if ($credit) {
			$notes[] = 'Gutschrift/Storno – bitte mit der Ursprungsrechnung verknüpfen';
		}
		return $inv;
	}

	/** @var string Hinweis aus der letzten Lieferantensuche (z. B. gleicher Name, andere OIB) */
	public $supplierHint = '';

	/**
	 * Lieferant suchen: 1. OIB/USt-IdNr. (OIB-Feld, USt-IdNr. mit oder ohne „HR“),
	 * 2. gleicher Name ohne Rechtsform/Satzzeichen (Name oder Alias), wenn dort keine andere OIB eingetragen ist.
	 * Fehlende OIB/USt-IdNr. beim gefundenen Lieferanten wird ergänzt.
	 *
	 * @param  array $p Partei aus dem eRačun
	 * @return int   rowid oder 0
	 */
	public function findSupplier($p)
	{
		$this->supplierHint = '';
		$oib = (string) $p['oib'];
		$vat = preg_match('/^\d{11}$/', (string) $p['vat']) ? 'HR'.$p['vat'] : (string) $p['vat'];
		$base = "SELECT s.rowid, s.nom, s.name_alias, s.siren, s.tva_intra, s.fournisseur FROM ".$this->db->prefix()."societe s"
			." WHERE s.entity IN (".getEntity('societe').") AND s.status = 1";
		$w = array();
		if ($oib !== '') {
			$w[] = "REPLACE(s.siren, ' ', '') = '".$this->db->escape($oib)."'";
			$w[] = "REPLACE(UPPER(s.tva_intra), ' ', '') IN ('HR".$this->db->escape($oib)."', '".$this->db->escape($oib)."')";
		}
		if ($vat !== '') {
			$w[] = "REPLACE(UPPER(s.tva_intra), ' ', '') = '".$this->db->escape($vat)."'";
		}
		$found = null;
		if ($w) {
			$res = $this->db->query($base." AND (".implode(' OR ', $w).") ORDER BY s.fournisseur DESC, s.rowid ASC".$this->db->plimit(1));
			if ($res && ($o = $this->db->fetch_object($res))) {
				$found = $o;
			}
		}
		if (!$found) {
			// gleicher Name (ohne Rechtsform, Groß-/Kleinschreibung, Leer- und Satzzeichen)
			$key = self::nameKey($p['name']);
			$key2 = self::nameKey($p['trade_name']);
			if ($key !== '' || $key2 !== '') {
				$res = $this->db->query($base." ORDER BY s.fournisseur DESC, s.rowid ASC");
				while ($res && ($o = $this->db->fetch_object($res))) {
					$k = array(self::nameKey($o->nom), self::nameKey($o->name_alias));
					if (!array_filter(array($key, $key2), function ($x) use ($k) {
						return $x !== '' && in_array($x, $k, true);
					})) {
						continue;
					}
					$theirs = preg_replace('/\D/', '', (string) $o->siren) ?: (preg_match('/^(?:HR)?(\d{11})$/i', str_replace(' ', '', (string) $o->tva_intra), $m) ? $m[1] : '');
					if ($oib !== '' && $theirs !== '' && $theirs !== $oib) {
						$this->supplierHint = 'Gleicher Name wie vorhandener Lieferant '.$o->nom.' (id '.$o->rowid.'), aber andere OIB ('.$theirs.') – prüfen bzw. zusammenführen';
						continue;
					}
					$found = $o;
					break;
				}
			}
		}
		if (!$found) {
			return 0;
		}
		// Lieferant ergänzen: Lieferanten-Kennzeichen, OIB, USt-IdNr. mit „HR“
		// direkt per SQL – Societe::update() prüft sonst ältere Lieferantennummern gegen die aktuelle Nummernvorlage
		$set = array();
		if (empty($found->fournisseur)) {
			$s = new Societe($this->db);
			if ($s->fetch($found->rowid) > 0) {
				$s->fournisseur = 1;
				$s->code_fournisseur = -1;
				$s->oldcopy = dol_clone($s, 1);
				$s->update($s->id, $GLOBALS['user'], 0, 0, 1);
			}
		}
		if ($oib !== '' && trim((string) $found->siren) === '') {
			$set[] = "siren = '".$this->db->escape($oib)."'";
		}
		$tv = str_replace(' ', '', (string) $found->tva_intra);
		if ($oib !== '' && ($tv === '' || $tv === $oib)) {
			$set[] = "tva_intra = 'HR".$this->db->escape($oib)."'";
		}
		if ($set) {
			$this->db->query("UPDATE ".$this->db->prefix()."societe SET ".implode(', ', $set)." WHERE rowid = ".((int) $found->rowid));
		}
		return (int) $found->rowid;
	}

	/**
	 * Vergleichsschlüssel für Firmennamen: ohne Rechtsform, Satz- und Leerzeichen, Kleinbuchstaben.
	 *
	 * @param  string $n
	 * @return string
	 */
	public static function nameKey($n)
	{
		$n = mb_strtolower(trim((string) $n), 'UTF-8');
		$n = preg_replace('/\b(j\.?\s*d\.?\s*o\.?\s*o\.?|d\.?\s*o\.?\s*o\.?|d\.?\s*d\.?|gmbh|ag|s\.?\s*p\.?|obrt|vl\.)(?=\W|$).*$/u', '', $n);
		$n = preg_replace('/[^\p{L}\p{N}]+/u', '', $n);
		return mb_strlen($n) >= 3 ? $n : '';
	}

	/**
	 * Lieferant aus den Angaben im eRačun anlegen.
	 *
	 * @return int rowid, <0 bei Fehler
	 */
	private function createSupplier($user, $p)
	{
		$s = new Societe($this->db);
		$s->name = $p['name'] !== '' ? $p['name'] : ('OIB '.$p['oib']);
		if ($p['trade_name'] !== '' && $p['trade_name'] !== $p['name']) {
			$s->name_alias = $p['trade_name'];
		}
		$s->fournisseur = 1;
		$s->code_fournisseur = -1;
		$s->client = 0;
		$s->address = $p['street'];
		$s->zip = $p['zip'];
		$s->town = $p['town'];
		$s->country_id = $p['country'] !== '' ? (int) dol_getIdFromCode($this->db, $p['country'], 'c_country', 'code', 'rowid') : 0;
		$s->idprof1 = $p['oib'];
		$vat = preg_match('/^\d{11}$/', $p['vat']) ? 'HR'.$p['vat'] : $p['vat'];
		$s->tva_intra = $vat !== '' ? $vat : ($p['oib'] !== '' ? 'HR'.$p['oib'] : '');
		$s->tva_assuj = 1;
		$s->email = $p['email'];
		$s->phone = $p['phone'];
		$s->note_private = 'Angelegt beim Import aus moj-eRačun ('.dol_print_date(dol_now(), 'day').').';
		$id = $s->create($user);
		if ($id <= 0) {
			$this->error = $s->error.' '.implode(' ', (array) $s->errors);
			return -1;
		}
		if ($p['iban'] !== '') {
			$b = new CompanyBankAccount($this->db);
			$b->socid = $id;
			$b->type = 'ban';
			$b->label = 'eRačun';
			$b->iban = $p['iban'];
			$b->proprio = $s->name;
			$b->owner_name = $s->name;
			$b->default_rib = 1;
			if ($b->create($user) > 0) {
				$b->update($user);
			}
		}
		return $id;
	}

	/**
	 * Vorhandene Lieferantenrechnung desselben Lieferanten:
	 * 1. gleiche Rechnungsnummer, 2. Rechnungsnummer = Poziv na broj des eRačun,
	 * 3. eine Ziffernfolge (mind. 6 Stellen) aus der Rechnungsnummer steckt in der vorhandenen Nummer und der Betrag ist gleich.
	 *
	 * @return FactureFournisseur|null
	 */
	private function findInvoice($socid, $number, $d = null)
	{
		global $conf;
		$norm = function ($x) {
			return strtoupper(preg_replace('/[\s\/\-_.]+/', '', (string) $x));
		};
		$res = $this->db->query("SELECT rowid, ref_supplier, total_ttc FROM ".$this->db->prefix()."facture_fourn WHERE fk_soc = ".((int) $socid)
			." AND entity = ".((int) $conf->entity)." ORDER BY rowid DESC");
		$hit = 0;
		$num = $norm($number);
		$pay = $d ? $norm($d['payment_id']) : '';
		$amount = $d ? ($d['doctype'] === 'creditnote' ? -1 : 1) * ($d['totals']['gross'] + $d['totals']['rounding']) : null;
		preg_match_all('/\d{6,}/', (string) $number, $mm);
		$cores = $mm[0];
		while ($res && ($o = $this->db->fetch_object($res))) {
			$ref = $norm($o->ref_supplier);
			if ($ref === '') {
				continue;
			}
			if ($ref === $num || ($pay !== '' && strlen($pay) >= 8 && $ref === $pay)) {
				$hit = $o->rowid;
				break;
			}
			if ($amount !== null && abs((float) $o->total_ttc - $amount) < 0.01) {
				foreach ($cores as $c) {
					if (strpos($ref, $c) !== false) {
						$hit = $o->rowid;
						break 2;
					}
				}
			}
		}
		if ($hit) {
			$f = new FactureFournisseur($this->db);
			if ($f->fetch($hit) > 0) {
				return $f;
			}
		}
		return null;
	}

	/**
	 * PDF, weitere Anlagen und das XML bei der Rechnung ablegen.
	 * Dateiname: JJJJ-MM-TT_Lieferant_Rechnungsnummer.pdf (Datum = Rechnungsdatum)
	 *
	 * @return string[] Dateinamen
	 */
	private function storeFiles($inv, $d, $xml, $soc)
	{
		global $conf;
		$dir = $conf->fournisseur->facture->dir_output.'/'.get_exdir($inv->id, 2, 0, 0, $inv, 'invoice_supplier').dol_sanitizeFileName($inv->ref);
		if (dol_mkdir($dir) < 0) {
			return array();
		}
		$name = !empty($soc->name_alias) ? $soc->name_alias : $soc->name;
		$name = trim(preg_replace('/[\s,]+(j\.\s?d\.\s?o\.\s?o\.|d\.\s?o\.\s?o\.|d\.\s?d\.|GmbH|AG|s\.p\.|obrt|vl\.)(?=\s|,|$).*$/iu', '', $name));
		$base = ($d['issue_date'] !== '' ? $d['issue_date'] : dol_print_date(dol_now(), '%Y-%m-%d')).'_'.dol_trunc($name, 40, 'right', 'UTF-8', 1).'_'.$d['number'];
		$base = dol_sanitizeFileName($base);
		$base = preg_replace('/_+/', '_', $base);
		$out = array();
		$pdfDone = false;
		$i = 0;
		foreach ($d['attachments'] as $a) {
			$i++;
			$isPdf = (stripos($a['mime'], 'pdf') !== false || preg_match('/\.pdf$/i', $a['filename']));
			if ($isPdf && !$pdfDone) {
				$fn = $base.'.pdf';
				$pdfDone = true;
			} else {
				$ext = pathinfo($a['filename'], PATHINFO_EXTENSION);
				$fn = $base.'_'.$i.'_'.dol_sanitizeFileName(pathinfo($a['filename'], PATHINFO_FILENAME)).($ext !== '' ? '.'.dol_sanitizeFileName($ext) : '');
			}
			if (!dol_is_file($dir.'/'.$fn)) {
				file_put_contents($dir.'/'.$fn, $a['data']);
				dolChmod($dir.'/'.$fn);
				addFileIntoDatabaseIndex($dir, $fn, '', 'uploaded', 0, $inv);
			}
			$out[] = $fn;
		}
		$fn = $base.'.xml';
		if (!dol_is_file($dir.'/'.$fn)) {
			file_put_contents($dir.'/'.$fn, $xml);
			dolChmod($dir.'/'.$fn);
			addFileIntoDatabaseIndex($dir, $fn, '', 'uploaded', 0, $inv);
		}
		$out[] = $fn;
		return $out;
	}

	/** Bei moj-eRačun als übernommen kennzeichnen (Einstellung) */
	private function notify($api, $eid)
	{
		if (getDolGlobalInt('MOJERACUN_NOTIFY_IMPORT', 1) && !$api->notifyImport($eid)) {
			dol_syslog('mojeracun notifyimport '.$eid.': '.$api->error, LOG_WARNING);
		}
	}

	/** @return object|null */
	public function getRow($eid)
	{
		global $conf;
		$res = $this->db->query("SELECT * FROM ".$this->db->prefix()."mojeracun_doc WHERE entity = ".((int) $conf->entity)." AND electronic_id = ".((int) $eid));
		return ($res && ($o = $this->db->fetch_object($res))) ? $o : null;
	}

	/**
	 * Zeile im Protokoll anlegen bzw. aktualisieren.
	 *
	 * @return string Status
	 */
	public function saveRow($r)
	{
		global $conf, $user;
		$f = array(
			'document_nr' => "'".$this->db->escape(dol_trunc((string) $r['document_nr'], 128, 'right', 'UTF-8', 1))."'",
			'doc_type_id' => (int) $r['doc_type_id'],
			'doc_type_name' => "'".$this->db->escape(dol_trunc((string) $r['doc_type_name'], 64, 'right', 'UTF-8', 1))."'",
			'sender_oib' => "'".$this->db->escape((string) $r['sender_oib'])."'",
			'sender_name' => "'".$this->db->escape(dol_trunc((string) $r['sender_name'], 255, 'right', 'UTF-8', 1))."'",
			'date_sent' => $r['date_sent'] ? "'".$this->db->idate($r['date_sent'])."'" : 'NULL',
			'amount' => $r['amount'] !== null && $r['amount'] !== '' ? (float) $r['amount'] : 'NULL',
			'status' => "'".$this->db->escape($r['status'])."'",
			'fk_facture_fourn' => !empty($r['fk_facture_fourn']) ? (int) $r['fk_facture_fourn'] : 'NULL',
			'fk_soc' => !empty($r['fk_soc']) ? (int) $r['fk_soc'] : 'NULL',
			'files' => "'".$this->db->escape(isset($r['files']) ? (string) $r['files'] : '')."'",
			'message' => "'".$this->db->escape(isset($r['message']) ? (string) $r['message'] : '')."'",
			'attempts' => (int) $r['attempts'],
			'date_import' => "'".$this->db->idate(dol_now())."'",
			'fk_user' => is_object($user) && !empty($user->id) ? (int) $user->id : 'NULL',
		);
		if ($this->getRow($r['electronic_id'])) {
			$set = array();
			foreach ($f as $k => $v) {
				$set[] = $k.' = '.$v;
			}
			$this->db->query("UPDATE ".$this->db->prefix()."mojeracun_doc SET ".implode(', ', $set)." WHERE entity = ".((int) $conf->entity)." AND electronic_id = ".((int) $r['electronic_id']));
		} else {
			$this->db->query("INSERT INTO ".$this->db->prefix()."mojeracun_doc (entity, electronic_id, ".implode(', ', array_keys($f)).", datec) VALUES ("
				.((int) $conf->entity).", ".((int) $r['electronic_id']).", ".implode(', ', $f).", '".$this->db->idate(dol_now())."')");
		}
		if ($r['status'] === self::ST_ERROR) {
			dol_syslog('mojeracun '.$r['electronic_id'].': '.$r['message'], LOG_WARNING);
		}
		return $r['status'];
	}
}
