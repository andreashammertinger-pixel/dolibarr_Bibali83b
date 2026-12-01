<?php
/* Copyright (C) 2026 Green Villa and Apartment Resorts d.o.o.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mojeracun/core/modules/modMojEracun.class.php
 * \brief   Modul-Deskriptor moj-eRačun: Eingangsrechnungen automatisch abholen
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modMojEracun extends DolibarrModules
{
	public function __construct($db)
	{
		global $conf;
		$this->db = $db;

		$this->numero = 591840;
		$this->rights_class = 'mojeracun';
		$this->family = 'financial';
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'moj-eRačun: Eingangsrechnungen automatisch abholen und als Lieferantenrechnung anlegen';
		$this->descriptionlong = 'Holt neue eRačuni aus dem Posteingang von moj-eRačun (API v2), legt Lieferanten und Lieferantenrechnungen (Entwurf) an und speichert PDF und XML mit vorangestelltem Rechnungsdatum.';
		$this->editor_name = 'Green Villa and Apartment Resorts d.o.o.';
		$this->editor_url = 'https://www.greenresorts.hr';
		$this->version = '1.1.1';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'supplier_invoice';

		$this->module_parts = array('triggers' => 0, 'models' => 0, 'css' => array(), 'js' => array(), 'hooks' => array());
		$this->dirs = array('/mojeracun/temp');
		$this->config_page_url = array('setup.php@mojeracun');

		$this->hidden = false;
		$this->depends = array('modSociete', 'modFournisseur', 'modCron');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('mojeracun@mojeracun');
		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(19, 0);

		$this->const = array(
			1 => array('MOJERACUN_NOTIFY_IMPORT', 'chaine', '1', 'Dokument bei moj-eRačun als übernommen kennzeichnen', 0, 'current', 0),
			2 => array('MOJERACUN_CREATE_SUPPLIER', 'chaine', '1', 'Unbekannte Lieferanten anlegen', 0, 'current', 0),
			3 => array('MOJERACUN_FETCH_HOUR', 'chaine', '6', 'Abholen täglich ab dieser Stunde (-1 = stündlich)', 0, 'current', 0),
		);

		if (!isModEnabled('mojeracun')) {
			$conf->mojeracun = new stdClass();
			$conf->mojeracun->enabled = 0;
		}

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();

		// stündlicher Job; holt täglich ab der eingestellten Uhrzeit (Standard 6:00) bzw. stündlich ab – nur mit Zugangsdaten
		$this->cronjobs = array(
			0 => array(
				'label' => 'MerCronLabel',
				'jobtype' => 'method',
				'class' => '/mojeracun/class/mojeracunimport.class.php',
				'objectname' => 'MojEracunImport',
				'method' => 'cronFetch',
				'parameters' => '',
				'comment' => 'Posteingang moj-eRačun abholen und als Lieferantenrechnung (Entwurf) anlegen',
				'frequency' => 1,
				'unitfrequency' => 3600,
				'priority' => 50,
				'status' => 1,
				'test' => 'isModEnabled("mojeracun")',
			),
		);

		$this->rights = array();
		$r = 0;
		$this->rights[$r] = array($this->numero.'01', 'Posteingang moj-eRačun ansehen', 'r', 0, 'read', '');
		$r++;
		$this->rights[$r] = array($this->numero.'02', 'Posteingang moj-eRačun abholen', 'w', 0, 'import', '');
		$r++;

		$this->menu = array();
		$r = 0;
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=suppliers_bills', 'type' => 'left', 'titre' => 'MerMenuInbox',
			'mainmenu' => 'billing', 'leftmenu' => 'mojeracun', 'url' => '/mojeracun/index.php',
			'langs' => 'mojeracun@mojeracun', 'position' => 1300, 'enabled' => 'isModEnabled("mojeracun")',
			'perms' => '$user->hasRight("mojeracun", "read")', 'target' => '', 'user' => 0,
		);
	}

	public function init($options = '')
	{
		$result = $this->_load_tables('/mojeracun/sql/');
		if ($result < 0) {
			return -1;
		}
		$this->remove($options);
		return $this->_init(array(), $options);
	}

	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
