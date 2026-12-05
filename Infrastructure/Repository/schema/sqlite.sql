CREATE TABLE graphs (
    id INTEGER NOT NULL,
    code TEXT COLLATE BINARY NOT NULL,
    root_node_id INTEGER NOT NULL,
    graph_version TEXT,
    dsl_version TEXT,
    schema_version TEXT,
    default_lang TEXT COLLATE BINARY,
    allowed_langs TEXT,
    PRIMARY KEY (id),
    UNIQUE (code)
);

CREATE TABLE graph_nodes (
    graph_id INTEGER NOT NULL,
    sort_order INTEGER NOT NULL,
    id INTEGER NOT NULL,
    is_terminal INTEGER NOT NULL,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id),
    UNIQUE (graph_id, id),
    CHECK (is_terminal IN (0, 1))
);

CREATE TABLE graph_edges (
    graph_id INTEGER NOT NULL,
    sort_order INTEGER NOT NULL,
    id INTEGER NOT NULL,
    from_node_id INTEGER NOT NULL,
    to_node_id INTEGER NOT NULL,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id),
    UNIQUE (graph_id, id)
);

CREATE TABLE graph_edge_labels (
    graph_id INTEGER NOT NULL,
    sort_order INTEGER NOT NULL,
    edge_id INTEGER NOT NULL,
    lang TEXT COLLATE BINARY NOT NULL,
    text TEXT NOT NULL,
    description TEXT,
    extras TEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id),
    UNIQUE (graph_id, edge_id, lang)
);

CREATE TABLE graph_node_metadata (
    graph_id INTEGER NOT NULL,
    sort_order INTEGER NOT NULL,
    id INTEGER NOT NULL,
    node_id INTEGER NOT NULL,
    lang TEXT COLLATE BINARY NOT NULL,
    title TEXT NOT NULL,
    subtitle TEXT,
    description TEXT,
    extras TEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id),
    UNIQUE (graph_id, id),
    UNIQUE (graph_id, node_id, lang)
);

CREATE TABLE graph_terminal_outputs (
    graph_id INTEGER NOT NULL,
    sort_order INTEGER NOT NULL,
    node_id INTEGER NOT NULL,
    type TEXT NOT NULL,
    url TEXT,
    label TEXT,
    open_behavior TEXT,
    lang TEXT COLLATE BINARY,
    content TEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id)
);

CREATE TABLE graph_edge_conditions (
    graph_id INTEGER NOT NULL,
    sort_order INTEGER NOT NULL,
    edge_id INTEGER NOT NULL,
    rule TEXT NOT NULL,
    params TEXT NOT NULL,
    version TEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id)
);

CREATE TABLE graph_webhooks (
    graph_id INTEGER NOT NULL,
    sort_order INTEGER NOT NULL,
    url TEXT NOT NULL,
    events TEXT NOT NULL,
    secret TEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id)
);

CREATE TABLE graph_node_webhooks (
    graph_id INTEGER NOT NULL,
    sort_order INTEGER NOT NULL,
    node_id INTEGER NOT NULL,
    url TEXT NOT NULL,
    events TEXT NOT NULL,
    secret TEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id)
);

CREATE TABLE graph_edge_webhooks (
    graph_id INTEGER NOT NULL,
    sort_order INTEGER NOT NULL,
    edge_id INTEGER NOT NULL,
    url TEXT NOT NULL,
    events TEXT NOT NULL,
    secret TEXT,
    PRIMARY KEY (graph_id, sort_order),
    CHECK (sort_order >= 0),
    FOREIGN KEY (graph_id) REFERENCES graphs(id)
);
