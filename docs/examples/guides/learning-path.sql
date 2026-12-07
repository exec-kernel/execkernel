-- SQL rows for the canonical learning-path.json graph.
-- Apply the complete ExecKernel SQLite or MySQL schema before these INSERTs.
-- Graph id 1 is the SQL adapter identity; learning-path is the canonical code.

INSERT INTO graphs (id, code, root_node_id, default_lang, allowed_langs) VALUES
    (1, 'learning-path', 10, 'en', '["en","es"]');

INSERT INTO graph_nodes (graph_id, sort_order, id, is_terminal) VALUES
    (1, 0, 10, 0),
    (1, 1, 20, 1),
    (1, 2, 30, 1);

INSERT INTO graph_edges (graph_id, sort_order, id, from_node_id, to_node_id) VALUES
    (1, 0, 101, 10, 20),
    (1, 1, 102, 10, 30);

INSERT INTO graph_edge_labels (graph_id, sort_order, edge_id, lang, text, description, extras) VALUES
    (1, 0, 101, 'en', 'Read the guide', NULL, NULL),
    (1, 1, 101, 'es', 'Leer la guía', NULL, NULL),
    (1, 2, 102, 'en', 'Practise in the browser', NULL, NULL),
    (1, 3, 102, 'es', 'Practicar en el navegador', NULL, NULL);

INSERT INTO graph_node_metadata (graph_id, sort_order, id, node_id, lang, title, subtitle, description, extras) VALUES
    (1, 0, 1, 10, 'en', 'How would you like to learn?', NULL, 'Choose a guide to read or an exercise to try.', '{"screen":"learning-choice"}'),
    (1, 1, 2, 10, 'es', '¿Cómo quieres aprender?', NULL, 'Elige una guía para leer o un ejercicio para practicar.', '{"screen":"learning-choice"}'),
    (1, 2, 3, 20, 'en', 'Guide selected', NULL, NULL, '{"mode":"guide"}'),
    (1, 3, 4, 20, 'es', 'Guía seleccionada', NULL, NULL, '{"mode":"guide"}'),
    (1, 4, 5, 30, 'en', 'Practice selected', NULL, NULL, '{"mode":"practice"}'),
    (1, 5, 6, 30, 'es', 'Práctica seleccionada', NULL, NULL, '{"mode":"practice"}');

INSERT INTO graph_terminal_outputs (graph_id, sort_order, node_id, type, url, label, open_behavior, lang, content) VALUES
    (1, 0, 20, 'content', NULL, NULL, NULL, 'en', 'Read the guide at your own pace.'),
    (1, 1, 20, 'url', 'https://example.org/learning/guide', 'Open the guide', NULL, 'en', NULL),
    (1, 2, 20, 'content', NULL, NULL, NULL, 'es', 'Lee la guía a tu ritmo.'),
    (1, 3, 20, 'url', 'https://example.org/learning/guide', 'Abrir la guía', NULL, 'es', NULL),
    (1, 4, 30, 'redirect', 'https://example.org/learning/practice', NULL, NULL, NULL, NULL);

INSERT INTO graph_edge_conditions (graph_id, sort_order, edge_id, rule, params, version) VALUES
    (1, 0, 102, 'context_value', '{"key":"practiceEnabled","operator":"==","value":true}', NULL);

-- This example has no webhook rows; all three webhook tables still exist.
