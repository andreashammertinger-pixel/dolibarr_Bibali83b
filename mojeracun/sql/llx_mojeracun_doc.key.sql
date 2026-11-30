ALTER TABLE llx_mojeracun_doc ADD UNIQUE INDEX uk_mojeracun_doc_eid (entity, electronic_id);
ALTER TABLE llx_mojeracun_doc ADD INDEX idx_mojeracun_doc_status (status);
ALTER TABLE llx_mojeracun_doc ADD INDEX idx_mojeracun_doc_invoice (fk_facture_fourn);
