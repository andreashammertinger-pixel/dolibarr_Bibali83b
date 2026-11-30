-- Protokoll der aus moj-eRačun abgeholten Dokumente (je Firma/entity)
CREATE TABLE llx_mojeracun_doc (
  rowid             integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
  entity            integer DEFAULT 1 NOT NULL,
  electronic_id     bigint NOT NULL,           -- ElectronicId bei moj-eRačun
  document_nr       varchar(128),
  doc_type_id       integer DEFAULT 0,
  doc_type_name     varchar(64),
  sender_oib        varchar(32),
  sender_name       varchar(255),
  date_sent         datetime,
  amount            double(24,8),
  status            varchar(16) NOT NULL,      -- imported | check | duplicate | skipped | error
  fk_facture_fourn  integer DEFAULT NULL,
  fk_soc            integer DEFAULT NULL,
  files             text,
  message           text,
  attempts          integer DEFAULT 0 NOT NULL,
  datec             datetime,
  date_import       datetime,
  tms               timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  fk_user           integer DEFAULT NULL
) ENGINE=innodb;
