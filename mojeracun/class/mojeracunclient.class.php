<?php
/* Copyright (C) 2026 Green Villa and Apartment Resorts d.o.o.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mojeracun/class/mojeracunclient.class.php
 * \brief   Zugriff auf die API von moj-eRačun (mer | Elektronički računi d.o.o.), Version 2
 *          Dokumentation: https://manual.moj-eracun.hr/documentation/api-specification-2/
 */
class MojEracunClient
{
	const URL_LIVE = 'https://www.moj-eracun.hr';
	const URL_DEMO = 'https://demo.moj-eracun.hr';

	/** @var string */
	public $error = '';
	/** @var int HTTP-Status der letzten Anfrage */
	public $httpCode = 0;

	private $base;
	private $auth;
	private $timeout;

	/**
	 * @param string $username  Benutzername (E-Mail oder ID von moj-eRačun)
	 * @param string $password  Passwort
	 * @param string $companyId OIB der Firma (Empfänger)
	 * @param string $softwareId ERP-Kennung (SoftwareId, von moj-eRačun vergeben)
	 * @param string $companyBu Organisationseinheit (nur wenn bei moj-eRačun angelegt)
	 * @param bool   $demo      Testumgebung demo.moj-eracun.hr verwenden
	 * @param string $baseUrl   abweichende Adresse (nur für Tests)
	 */
	public function __construct($username, $password, $companyId, $softwareId, $companyBu = '', $demo = false, $baseUrl = '')
	{
		$this->base = rtrim($baseUrl !== '' ? $baseUrl : ($demo ? self::URL_DEMO : self::URL_LIVE), '/');
		$this->auth = array(
			'Username' => (string) $username,
			'Password' => (string) $password,
			'CompanyId' => (string) $companyId,
			'SoftwareId' => (string) $softwareId,
		);
		if ((string) $companyBu !== '') {
			$this->auth['CompanyBu'] = (string) $companyBu;
		}
		$this->timeout = 120;
	}

	/**
	 * Erreichbarkeit des Dienstes.
	 *
	 * @return bool
	 */
	public function ping()
	{
		$r = $this->request('GET', '/apis/v2/Ping/');
		return is_array($r) && isset($r['Status']) && strtolower($r['Status']) === 'ok';
	}

	/**
	 * Posteingang abfragen (max. 10000 Dokumente je Abfrage).
	 *
	 * @param  string     $from   Datum (YYYY-MM-DD oder YYYY-MM-DDThh:mm:ss), Versanddatum
	 * @param  string     $to     Datum
	 * @param  int|null   $statusId 30 = gesendet (noch nicht abgeholt), 40 = abgeholt
	 * @param  int|null   $electronicId einzelnes Dokument
	 * @return array|null Liste der Dokumente
	 */
	public function queryInbox($from = '', $to = '', $statusId = null, $electronicId = null)
	{
		$body = $this->auth;
		if ($from !== '') {
			$body['From'] = $from;
		}
		if ($to !== '') {
			$body['To'] = $to;
		}
		if ($statusId !== null) {
			$body['StatusId'] = (int) $statusId;
		}
		if ($electronicId !== null) {
			$body['ElectronicId'] = (int) $electronicId;
		}
		$r = $this->request('POST', '/apis/v2/queryInbox', $body);
		if ($r === null) {
			return null;
		}
		if (!is_array($r) || ($r && !isset($r[0]) && !array_key_exists('ElectronicId', $r))) {
			$this->error = $this->errorText($r);
			return null;
		}
		return isset($r['ElectronicId']) ? array($r) : $r;
	}

	/**
	 * Ein Dokument abholen (UBL-XML). Danach gilt es bei moj-eRačun als abgeholt (Status 40).
	 *
	 * @param  int         $electronicId
	 * @return string|null XML
	 */
	public function receive($electronicId)
	{
		$body = $this->auth + array('ElectronicId' => (int) $electronicId);
		$raw = $this->request('POST', '/apis/v2/receive', $body, true);
		if ($raw === null) {
			return null;
		}
		$t = ltrim($raw);
		if ($t !== '' && $t[0] === '"') {
			$t = json_decode($t, true); // XML als JSON-Zeichenkette
		} elseif ($t !== '' && $t[0] === '{') {
			$this->error = $this->errorText(json_decode($t, true));
			return null;
		}
		if (!is_string($t) || strpos($t, '<') === false) {
			$this->error = 'Antwort enthält kein XML';
			return null;
		}
		return $t;
	}

	/**
	 * Dokument bei moj-eRačun als „in ERP übernommen“ kennzeichnen (Feld Imported im Posteingang).
	 *
	 * @param  int  $electronicId
	 * @return bool
	 */
	public function notifyImport($electronicId)
	{
		$r = $this->request('POST', '/apis/v2/notifyimport/'.((int) $electronicId), $this->auth);
		return $r !== null && $this->httpCode < 300;
	}

	/**
	 * HTTP-Anfrage.
	 *
	 * @param  string     $method GET|POST
	 * @param  string     $path
	 * @param  array|null $body   wird als JSON gesendet
	 * @param  bool       $raw    Rohtext statt JSON zurückgeben
	 * @return mixed|null         null bei Fehler ($this->error)
	 */
	private function request($method, $path, $body = null, $raw = false)
	{
		$this->error = '';
		$this->httpCode = 0;
		$ch = curl_init($this->base.$path);
		$headers = array('Accept: application/json', 'Accept-Charset: utf-8');
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 20);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS | CURLPROTO_HTTP);
		if ($method === 'POST') {
			curl_setopt($ch, CURLOPT_POST, true);
			curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body === null ? new stdClass() : $body, JSON_UNESCAPED_UNICODE));
			$headers[] = 'Content-Type: application/json; charset=utf-8';
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		$resp = curl_exec($ch);
		$this->httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if ($resp === false) {
			$this->error = 'Verbindung zu moj-eRačun fehlgeschlagen: '.curl_error($ch);
			curl_close($ch);
			return null;
		}
		curl_close($ch);
		if ($this->httpCode >= 400) {
			$j = json_decode($resp, true);
			$this->error = 'HTTP '.$this->httpCode.': '.($j !== null ? $this->errorText($j) : mojeracunShort($resp));
			return null;
		}
		if ($raw) {
			return $resp;
		}
		$j = json_decode($resp, true);
		if ($j === null && trim($resp) !== '' && trim($resp) !== 'null') {
			$this->error = 'Unerwartete Antwort: '.mojeracunShort($resp);
			return null;
		}
		return $j === null ? array() : $j;
	}

	/**
	 * Fehlermeldungen der API (Format {"Feld":{"Value":..,"Messages":[..]}} oder {"message":..}) als Text.
	 *
	 * @param  mixed  $j
	 * @return string
	 */
	public function errorText($j)
	{
		if (!is_array($j)) {
			return 'Unerwartete Antwort';
		}
		if (isset($j['message'])) {
			return (string) $j['message'];
		}
		if (isset($j['Message'])) {
			return (string) $j['Message'];
		}
		$out = array();
		foreach ($j as $k => $v) {
			if (is_array($v) && isset($v['Messages'])) {
				$out[] = $k.': '.implode(' ', (array) $v['Messages']);
			}
		}
		return $out ? implode('; ', $out) : 'Unerwartete Antwort';
	}
}

if (!function_exists('mojeracunShort')) {
	/** Kurzer Auszug einer Antwort für Fehlermeldungen */
	function mojeracunShort($s, $n = 300)
	{
		$s = trim(strip_tags((string) $s));
		return function_exists('mb_substr') ? mb_substr($s, 0, $n) : substr($s, 0, $n);
	}
}
