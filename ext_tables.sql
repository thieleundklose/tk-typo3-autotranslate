#
# Table structure for extending table 'pages'
#
CREATE TABLE pages (
    autotranslate_exclude tinyint(4) DEFAULT '0' NOT NULL,
    autotranslate_languages varchar(255) DEFAULT NULL,
    autotranslate_last int(11) DEFAULT '0' NOT NULL,
    autotranslate_glossaries text,
);

CREATE TABLE tx_autotranslate_glossary (
    title varchar(255) DEFAULT '' NOT NULL,
    is_global smallint DEFAULT '0' NOT NULL,
    source_language varchar(63) DEFAULT '' NOT NULL,
    target_language varchar(63) DEFAULT '' NOT NULL,
    entries int unsigned DEFAULT '0' NOT NULL,
    published_terms mediumtext,
    KEY pid (pid)
);

CREATE TABLE tx_autotranslate_glossary_entry (
    glossary int unsigned DEFAULT '0' NOT NULL,
    source_language varchar(63) DEFAULT '' NOT NULL,
    target_language varchar(63) DEFAULT '' NOT NULL,
    source_term text NOT NULL,
    target_term text NOT NULL,
    KEY glossary (glossary)
);

CREATE TABLE tx_autotranslate_glossary_resource (
    fingerprint char(64) DEFAULT '' NOT NULL,
    remote_id varchar(64) DEFAULT '' NOT NULL,
    source_lang varchar(63) DEFAULT '' NOT NULL,
    target_lang varchar(63) DEFAULT '' NOT NULL,
    dictionary_checksum char(64) DEFAULT '' NOT NULL,
    PRIMARY KEY (fingerprint),
    KEY remote_dictionary (remote_id, source_lang, target_lang)
);

#
# Table structure for extending table 'tt_content'
#
CREATE TABLE tt_content (
    autotranslate_exclude tinyint(4) DEFAULT '0' NOT NULL,
    autotranslate_languages varchar(255) DEFAULT NULL,
    autotranslate_last int(11) DEFAULT '0' NOT NULL,
);

#
# Table structure for extending table 'tx_news_domain_model_news'
#
CREATE TABLE tx_news_domain_model_news (
    -- Bugfix:
    -- Sql statement includes uid to prevent db compare bug if news extension is installed after autotranslate.
    uid int(11) NOT NULL auto_increment,
    autotranslate_exclude tinyint(4) DEFAULT '0' NOT NULL,
    autotranslate_languages varchar(255) DEFAULT NULL,
    autotranslate_last int(11) DEFAULT '0' NOT NULL,
    PRIMARY KEY (uid),
);

#
# Table structure for extending table 'sys_file_reference'
#
CREATE TABLE sys_file_reference (
    autotranslate_exclude tinyint(4) DEFAULT '0' NOT NULL,
    autotranslate_last int(11) DEFAULT '0' NOT NULL,
);

#
# Table structure for extending table 'sys_file_metadata'
#
CREATE TABLE sys_file_metadata (
    autotranslate_exclude tinyint(4) DEFAULT '0' NOT NULL,
    autotranslate_languages varchar(255) DEFAULT NULL,
    autotranslate_last int(11) DEFAULT '0' NOT NULL,
);

CREATE TABLE tx_autotranslate_batch_item (
    sys_language_uid int(11) DEFAULT '0' NOT NULL,
    priority varchar(255) DEFAULT '' NOT NULL,
    translate int(11) unsigned DEFAULT '0' NOT NULL,
    translated int(11) unsigned,
    mode varchar(255) DEFAULT '' NOT NULL,
    frequency varchar(255) DEFAULT '' NOT NULL,
    error text,

    KEY pid (pid)
);

CREATE TABLE tx_autotranslate_log (
    request_id varchar(13) DEFAULT '' NOT NULL,
    time_micro double(16, 4) NOT NULL default '0',
    component varchar(255) DEFAULT '' NOT NULL,
    level tinyint(1) unsigned DEFAULT '0' NOT NULL,
    message text,
    data text,

    KEY request (request_id),
    KEY time_micro (time_micro)
);
