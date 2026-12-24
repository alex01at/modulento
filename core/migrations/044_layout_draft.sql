-- Changes made on a page itself (or in its form) are collected in a draft and
-- become visible to visitors when it is published. One draft per page, shared
-- by all administrators; "scope" is "home" or "page:<id>".
CREATE TABLE layout_draft (
    scope VARCHAR(32) NOT NULL PRIMARY KEY,
    -- The step that is shown now; undo and redo only move this number.
    seq INT UNSIGNED NOT NULL,
    -- Changes with every write: a second tab or administrator still working
    -- on an older state is told instead of overwriting the newer one.
    version BIGINT UNSIGNED NOT NULL,
    -- The published page the draft started from, to notice when that changed.
    base_hash CHAR(40) NOT NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE layout_step (
    scope VARCHAR(32) NOT NULL,
    seq INT UNSIGNED NOT NULL,
    tag VARCHAR(64) NOT NULL DEFAULT '',
    data MEDIUMTEXT NOT NULL,
    PRIMARY KEY (scope, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The home page is one setting; with long texts in several languages 64 KB
-- are not enough.
ALTER TABLE setting MODIFY value MEDIUMTEXT NOT NULL;
