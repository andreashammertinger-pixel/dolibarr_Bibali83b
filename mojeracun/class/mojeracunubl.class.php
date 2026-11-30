<?php
/* Copyright (C) 2026 Green Villa and Apartment Resorts d.o.o.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mojeracun/class/mojeracunubl.class.php
 * \brief   Liest einen eRačun (UBL 2.1 Invoice/CreditNote, HR CIUS 2025) in ein einfaches Array.
 *          Ohne Abhängigkeit von Dolibarr, damit auch per Kommandozeile testbar.
 */
class MojEracunUbl
{
	/** @var string Fehlermeldung */
	public $error = '';

	/** @var DOMXPath */
	private $xp;

	/**
	 * eRačun lesen.
	 *
	 * @param  string     $xml  XML-Text (auch eingebettet in eine Hülle des Anbieters)
	 * @return array|null       Daten oder null bei Fehler ($this->error)
	 */
	public function parse($xml)
	{
		$this->error = '';
		$xml = (string) $xml;
		if (strncmp($xml, "\xEF\xBB\xBF", 3) === 0) {
			$xml = substr($xml, 3);
		}
		$dom = new DOMDocument();
		$prev = libxml_use_internal_errors(true);
		$ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);
		if (!$ok) {
			$this->error = 'XML nicht lesbar';
			return null;
		}
		$this->xp = new DOMXPath($dom);
		// Invoice oder CreditNote – direkt oder in einer Hülle
		$root = $this->first('//*[local-name()="Invoice" or local-name()="CreditNote"][*[local-name()="ID"]]');
		if (!$root) {
			$this->error = 'Kein UBL-Rechnungsdokument (Invoice/CreditNote) gefunden';
			return null;
		}
		$isCredit = ($root->localName === 'CreditNote');
		$d = array(
			'doctype' => $isCredit ? 'creditnote' : 'invoice',
			'typecode' => $this->val($root, $isCredit ? 'CreditNoteTypeCode' : 'InvoiceTypeCode'),
			'number' => $this->val($root, 'ID'),
			'issue_date' => $this->val($root, 'IssueDate'),
			'due_date' => $this->val($root, 'DueDate'),
			'currency' => $this->val($root, 'DocumentCurrencyCode'),
			'note' => trim(implode("\n", $this->vals($root, 'Note'))),
			'buyer_reference' => $this->val($root, 'BuyerReference'),
			'order_reference' => $this->val($root, 'OrderReference/ID'),
			'billing_references' => $this->vals($root, 'BillingReference/InvoiceDocumentReference/ID'),
			'period_start' => $this->val($root, 'InvoicePeriod/StartDate'),
			'period_end' => $this->val($root, 'InvoicePeriod/EndDate'),
			'supplier' => $this->party($this->first('*[local-name()="AccountingSupplierParty"]/*[local-name()="Party"]', $root)),
			'customer' => $this->party($this->first('*[local-name()="AccountingCustomerParty"]/*[local-name()="Party"]', $root)),
			'payment_means_code' => $this->val($root, 'PaymentMeans/PaymentMeansCode'),
			'payment_id' => $this->val($root, 'PaymentMeans/PaymentID'),
			'iban' => strtoupper(str_replace(' ', '', $this->val($root, 'PaymentMeans/PayeeFinancialAccount/ID'))),
			'payment_terms' => $this->val($root, 'PaymentTerms/Note'),
			'lines' => array(),
			'charges' => array(),
			'vat' => array(),
			'reverse_charge' => false,
			'attachments' => array(),
		);
		if ($d['due_date'] === '') {
			$d['due_date'] = $this->val($root, 'PaymentMeans/PaymentDueDate');
		}
		if ($d['supplier']['iban'] === '' && $d['iban'] !== '') {
			$d['supplier']['iban'] = $d['iban'];
		}

		// Positionen
		$lineTag = $isCredit ? 'CreditNoteLine' : 'InvoiceLine';
		$qtyTag = $isCredit ? 'CreditedQuantity' : 'InvoicedQuantity';
		foreach ($this->nodes('*[local-name()="'.$lineTag.'"]', $root) as $ln) {
			$net = $this->num($this->val($ln, 'LineExtensionAmount'));
			$qty = $this->num($this->val($ln, $qtyTag));
			$name = $this->val($ln, 'Item/Name');
			$desc = $this->val($ln, 'Item/Description');
			$note = $this->val($ln, 'Note');
			$text = trim($name.($desc !== '' && $desc !== $name ? ' – '.$desc : '').($note !== '' ? ' ('.$note.')' : ''));
			$cat = strtoupper($this->val($ln, 'Item/ClassifiedTaxCategory/ID'));
			$rate = $this->num($this->val($ln, 'Item/ClassifiedTaxCategory/Percent'));
			if (in_array($cat, array('E', 'AE', 'Z', 'O', 'K', 'G'), true)) {
				$rate = 0.0;
			}
			if ($cat === 'AE') {
				$d['reverse_charge'] = true;
			}
			$period = trim($this->val($ln, 'InvoicePeriod/StartDate').' – '.$this->val($ln, 'InvoicePeriod/EndDate'), ' –');
			$d['lines'][] = array(
				'desc' => $text !== '' ? $text : ('Position '.$this->val($ln, 'ID')),
				'qty' => $qty,
				'unit' => $this->attr($ln, $qtyTag, 'unitCode'),
				'net' => $net,
				'unit_price' => abs($qty) > 0.0000001 ? $net / $qty : $net,
				'vat_rate' => $rate,
				'vat_category' => $cat,
				'vat_name' => $this->val($ln, 'Item/ClassifiedTaxCategory/Name'),
				'kpd' => $this->val($ln, 'Item/CommodityClassification/ItemClassificationCode'),
				'period' => $period,
			);
		}

		// Nachlässe/Zuschläge auf Belegebene (z. B. Rabatt, Porez na potrošnju)
		foreach ($this->nodes('*[local-name()="AllowanceCharge"]', $root) as $ac) {
			$isCharge = strtolower($this->val($ac, 'ChargeIndicator')) === 'true';
			$amt = $this->num($this->val($ac, 'Amount'));
			$cat = strtoupper($this->val($ac, 'TaxCategory/ID'));
			$rate = in_array($cat, array('E', 'AE', 'Z', 'O', 'K', 'G'), true) ? 0.0 : $this->num($this->val($ac, 'TaxCategory/Percent'));
			$reason = $this->val($ac, 'AllowanceChargeReason');
			$d['charges'][] = array(
				'desc' => ($reason !== '' ? $reason : ($isCharge ? 'Zuschlag' : 'Nachlass')),
				'amount' => $isCharge ? $amt : -$amt,
				'vat_rate' => $rate,
				'vat_category' => $cat,
			);
		}

		// MwSt-Aufstellung
		foreach ($this->nodes('*[local-name()="TaxTotal"]/*[local-name()="TaxSubtotal"]', $root) as $ts) {
			$d['vat'][] = array(
				'category' => strtoupper($this->val($ts, 'TaxCategory/ID')),
				'rate' => $this->num($this->val($ts, 'TaxCategory/Percent')),
				'base' => $this->num($this->val($ts, 'TaxableAmount')),
				'tax' => $this->num($this->val($ts, 'TaxAmount')),
				'exemption' => $this->val($ts, 'TaxCategory/TaxExemptionReason'),
			);
			if (strtoupper($this->val($ts, 'TaxCategory/ID')) === 'AE') {
				$d['reverse_charge'] = true;
			}
		}

		$d['totals'] = array(
			'lines' => $this->num($this->val($root, 'LegalMonetaryTotal/LineExtensionAmount')),
			'net' => $this->num($this->val($root, 'LegalMonetaryTotal/TaxExclusiveAmount')),
			'gross' => $this->num($this->val($root, 'LegalMonetaryTotal/TaxInclusiveAmount')),
			'prepaid' => $this->num($this->val($root, 'LegalMonetaryTotal/PrepaidAmount')),
			'rounding' => $this->num($this->val($root, 'LegalMonetaryTotal/PayableRoundingAmount')),
			'payable' => $this->num($this->val($root, 'LegalMonetaryTotal/PayableAmount')),
			'vat' => $this->num($this->val($root, 'TaxTotal/TaxAmount')),
		);

		// Eingebettete Dateien (Visualisierung als PDF, weitere Anlagen)
		$n = 0;
		foreach ($this->nodes('*[local-name()="AdditionalDocumentReference"]', $root) as $ref) {
			$bin = $this->first('*[local-name()="Attachment"]/*[local-name()="EmbeddedDocumentBinaryObject"]', $ref);
			if (!$bin) {
				continue;
			}
			$data = base64_decode(preg_replace('/\s+/', '', $bin->textContent), true);
			if ($data === false || $data === '') {
				continue;
			}
			$n++;
			$mime = $bin->getAttribute('mimeCode');
			$fn = $bin->getAttribute('filename');
			if ($fn === '') {
				$fn = 'prilog-'.$n.$this->extForMime($mime);
			}
			$d['attachments'][] = array(
				'filename' => $fn,
				'mime' => $mime,
				'doctype' => $this->val($ref, 'DocumentType'),
				'description' => $this->val($ref, 'DocumentDescription'),
				'data' => $data,
			);
		}
		return $d;
	}

	/**
	 * Angaben zu einer Partei (Lieferant oder Kunde).
	 *
	 * @param  DOMNode|null $p Knoten cac:Party
	 * @return array
	 */
	private function party($p)
	{
		$r = array('name' => '', 'trade_name' => '', 'oib' => '', 'vat' => '', 'street' => '', 'zip' => '', 'town' => '',
			'country' => '', 'email' => '', 'phone' => '', 'iban' => '', 'endpoint' => '');
		if (!$p) {
			return $r;
		}
		$r['name'] = $this->val($p, 'PartyLegalEntity/RegistrationName');
		$r['trade_name'] = $this->val($p, 'PartyName/Name');
		if ($r['name'] === '') {
			$r['name'] = $r['trade_name'];
		}
		$r['endpoint'] = $this->val($p, 'EndpointID');
		$r['vat'] = strtoupper(str_replace(' ', '', $this->val($p, 'PartyTaxScheme/CompanyID')));
		$legal = str_replace(' ', '', $this->val($p, 'PartyLegalEntity/CompanyID'));
		foreach (array($legal, $r['endpoint'], $r['vat'], $this->val($p, 'PartyIdentification/ID')) as $cand) {
			if (preg_match('/^(?:HR)?(\d{11})$/i', str_replace(' ', '', $cand), $m)) {
				$r['oib'] = $m[1];
				break;
			}
		}
		$r['street'] = trim($this->val($p, 'PostalAddress/StreetName').' '.$this->val($p, 'PostalAddress/AdditionalStreetName'));
		$r['zip'] = $this->val($p, 'PostalAddress/PostalZone');
		$r['town'] = $this->val($p, 'PostalAddress/CityName');
		$r['country'] = strtoupper($this->val($p, 'PostalAddress/Country/IdentificationCode'));
		$r['email'] = $this->val($p, 'Contact/ElectronicMail');
		$r['phone'] = $this->val($p, 'Contact/Telephone');
		if ($r['country'] === '' && $r['oib'] !== '') {
			$r['country'] = 'HR';
		}
		return $r;
	}

	/**
	 * Prüft die OIB (ISO 7064, MOD 11,10).
	 *
	 * @param  string $oib
	 * @return bool
	 */
	public static function isValidOib($oib)
	{
		if (!preg_match('/^\d{11}$/', (string) $oib)) {
			return false;
		}
		$a = 10;
		for ($i = 0; $i < 10; $i++) {
			$a = ($a + (int) $oib[$i]) % 10;
			if ($a === 0) {
				$a = 10;
			}
			$a = ($a * 2) % 11;
		}
		$k = 11 - $a;
		if ($k === 10) {
			$k = 0;
		}
		return $k === (int) $oib[10];
	}

	/** Dateiendung zu einem MIME-Typ */
	private function extForMime($mime)
	{
		$map = array('application/pdf' => '.pdf', 'image/png' => '.png', 'image/jpeg' => '.jpg', 'text/csv' => '.csv',
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => '.xlsx', 'application/vnd.oasis.opendocument.spreadsheet' => '.ods',
			'text/xml' => '.xml', 'application/xml' => '.xml');
		return isset($map[strtolower($mime)]) ? $map[strtolower($mime)] : '.bin';
	}

	/** Pfad aus Elementnamen (ohne Präfix) in XPath mit local-name() umwandeln */
	private function path($p)
	{
		$out = array();
		foreach (explode('/', $p) as $seg) {
			$out[] = '*[local-name()="'.$seg.'"]';
		}
		return implode('/', $out);
	}

	/** @return DOMNode|null */
	private function first($q, $ctx = null)
	{
		$l = $ctx ? $this->xp->query($q, $ctx) : $this->xp->query($q);
		return ($l && $l->length) ? $l->item(0) : null;
	}

	/** @return DOMNode[] */
	private function nodes($q, $ctx)
	{
		$l = $this->xp->query($q, $ctx);
		$r = array();
		if ($l) {
			foreach ($l as $n) {
				$r[] = $n;
			}
		}
		return $r;
	}

	/** Text des ersten Treffers */
	private function val($ctx, $p)
	{
		$n = $this->first($this->path($p), $ctx);
		return $n ? trim($n->textContent) : '';
	}

	/** Texte aller Treffer */
	private function vals($ctx, $p)
	{
		$r = array();
		foreach ($this->nodes($this->path($p), $ctx) as $n) {
			if (trim($n->textContent) !== '') {
				$r[] = trim($n->textContent);
			}
		}
		return $r;
	}

	/** Attribut des ersten Treffers */
	private function attr($ctx, $p, $a)
	{
		$n = $this->first($this->path($p), $ctx);
		return ($n instanceof DOMElement) ? $n->getAttribute($a) : '';
	}

	/** Zahl aus XML (Punkt als Dezimaltrenner) */
	private function num($s)
	{
		$s = trim((string) $s);
		return $s === '' ? 0.0 : (float) $s;
	}
}
