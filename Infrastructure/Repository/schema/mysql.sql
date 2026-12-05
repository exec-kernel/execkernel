CREATE TABLE graphs (
    id BIGINT NOT NULL,
    code VARBINARY(1024) NOT NULL,
    root_node_id BIGINT NOT NULL,
    graph_version VARCHAR(255),
    dsl_version VARCHAR(255),
    schema_version VARCHAR(255),
    default_lang VARCHAR(64) COLLATE utf8mb4_bin,
    allowed_langs LONGTEXT,
    PRIMARY KEY (id),
    UNIQUE (code)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE graph_nodes (
    graph_id BIGINT NOT NULL,
    sort_order BIGINT NOT NULL,
    id BIGINT NOT NULL,
    is_terminal TINYINT NOT NULL,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id),
    UNIQUE (graph_id, id),
    CHECK (is_terminal IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE graph_edges (
    graph_id BIGINT NOT NULL,
    sort_order BIGINT NOT NULL,
    id BIGINT NOT NULL,
    from_node_id BIGINT NOT NULL,
    to_node_id BIGINT NOT NULL,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id),
    UNIQUE (graph_id, id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE graph_edge_labels (
    graph_id BIGINT NOT NULL,
    sort_order BIGINT NOT NULL,
    edge_id BIGINT NOT NULL,
    lang VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    text LONGTEXT NOT NULL,
    description LONGTEXT,
    extras LONGTEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id),
    UNIQUE (graph_id, edge_id, lang)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE graph_node_metadata (
    graph_id BIGINT NOT NULL,
    sort_order BIGINT NOT NULL,
    id BIGINT NOT NULL,
    node_id BIGINT NOT NULL,
    lang VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    title LONGTEXT NOT NULL,
    subtitle LONGTEXT,
    description LONGTEXT,
    extras LONGTEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id),
    UNIQUE (graph_id, id),
    UNIQUE (graph_id, node_id, lang)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE graph_terminal_outputs (
    graph_id BIGINT NOT NULL,
    sort_order BIGINT NOT NULL,
    node_id BIGINT NOT NULL,
    type VARCHAR(255) NOT NULL,
    url LONGTEXT,
    label LONGTEXT,
    open_behavior VARCHAR(255),
    lang VARCHAR(64) COLLATE utf8mb4_bin,
    content LONGTEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE graph_edge_conditions (
    graph_id BIGINT NOT NULL,
    sort_order BIGINT NOT NULL,
    edge_id BIGINT NOT NULL,
    rule VARCHAR(255) NOT NULL,
    params LONGTEXT NOT NULL,
    version VARCHAR(255),
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE graph_webhooks (
    graph_id BIGINT NOT NULL,
    sort_order BIGINT NOT NULL,
    url LONGTEXT NOT NULL,
    events LONGTEXT NOT NULL,
    secret LONGTEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE graph_node_webhooks (
    graph_id BIGINT NOT NULL,
    sort_order BIGINT NOT NULL,
    node_id BIGINT NOT NULL,
    url LONGTEXT NOT NULL,
    events LONGTEXT NOT NULL,
    secret LONGTEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE graph_edge_webhooks (
    graph_id BIGINT NOT NULL,
    sort_order BIGINT NOT NULL,
    edge_id BIGINT NOT NULL,
    url LONGTEXT NOT NULL,
    events LONGTEXT NOT NULL,
    secret LONGTEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
