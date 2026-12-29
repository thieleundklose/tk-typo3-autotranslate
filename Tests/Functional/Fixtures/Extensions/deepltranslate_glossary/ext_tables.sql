CREATE TABLE tx_deepltranslate_glossary (
    uid int unsigned NOT NULL auto_increment,
    pid int DEFAULT 0 NOT NULL,
    deleted smallint DEFAULT 0 NOT NULL,
    glossary_id varchar(64) DEFAULT '' NOT NULL,
    source_lang varchar(10) DEFAULT '' NOT NULL,
    target_lang varchar(10) DEFAULT '' NOT NULL,
    PRIMARY KEY (uid)
);
