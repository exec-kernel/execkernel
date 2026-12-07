# Product Configurator — functional design

[Español](DESIGN.es.md)

Vector Workstations is a proposed fictional premium hardware shop, using the installed local PHP SDK. Components, names, specifications and prices are synthetic, not real hardware recommendations or performance claims. No actual order, payment, stock reservation or shipping.

## Catalog and rules

fixtures/catalog.v1.json: 13 selectable components across CPU (2), motherboard (2), RAM (4), GPU (3), PSU (2), plus fixed case/cooler/1 TB SSD bundle (240 EUR). Two fictitious socket platforms L4/DDR4 and A5/DDR5; 32/64 GB RAM; 8/12/16 GB VRAM; 650/850 W sources. Prices in EUR integer minor units, one item per category. Budgets 1,000/1,500/2,200 EUR. Fictional usage presets: development unrestricted, AI requires 16 GB VRAM, virtualization 64 GB RAM, video 12 GB VRAM. The graph owns socket, memory generation, profile and PSU constraints. Minimum PSU specifications describe this fictional whole system, not real electrical sizing.

## Strict graph

product-configurator graph id 62003 rev1.0.0, EN/ES, strict DSL/schema1.0: 27 nodes, 39 edges, 42 context_value conditions. ExecKernel forbids parallel edges between the same node pair. Each component option edge e leads to its own acknowledgement node 1000+e; actual continuation edge 2000+e leads to the next category. No motor modification, no fabricated transitions, no atomic multi-transition claim.

10 CPU ->20 board ->30 RAM ->40 GPU ->50 PSU ->60 review (through acknowledgement nodes). Review 601 within budget ->90; 602 explicitly accept above budget ->91; 603 reconsider GPU ->70. At 70 choose one compatible different GPU (701-703) or keep (704), acknowledge, then 80 revised review ->90/91 (801/802); no second reconsideration. GPU reconsideration retains CPU/board/RAM/PSU and initial_gpu_id. Original GPU cannot be selected as an alternative; keep always offers a route. No undo history. Other changes require reset. Overbudget compatibility is allowed only through explicitly labeled acceptance.

## Context and candidate preview

Start from authorized profile and budget with bundle total and remaining. Resolve category/SKU on server. Patch choice, selected category ID and factual attributes from catalog (cpu_socket, board_memory, ram_gb, gpu_vram_gb, gpu_min_psu_w, psu_w); initial_gpu_id only at first GPU choice. Derive totals arithmetically from confirmed IDs plus candidate, replacing any previous GPU. remaining_minor = budget_minor - total_minor. Eligibility is not calculated in frontend or service: conditions compare candidate identity and previous attributes against static graph literals, including budget margin. Use getPayload with each candidate against the same confirmed state and revision, without writing. On confirmation reconstruct candidate and call SDK navigate with actual edge; reject mismatched edge/SKU or arbitrary client facts. Separate projected from committed price/state. Show blocked options, actual availability and reported reasons; no invented explanations. When no candidate is provided, do not classify component options as incompatible based on that payload alone. Test-only compatibility oracle is independent of the production graph.

## UI

Own dark graphite/violet premium configurator, technical typography, original component SVG illustrations, profile and budget selection, category rail, product specification grid, persistent build/price summary, preview price and selection confirmation/continuation. Responsive compact summary on mobile. No reuse of Returns checkout or Northline chat. Inspector read-only and optional; candidate distinct from committed state. Final compatible parts list, price, explicit overbudget acceptance and one GPU reconsideration. No real purchase. See Spanish design for edge table, conceptual layout and detailed fields.

## Backend contract

The implemented endpoints, payloads and recovery rules are documented in [API.md](API.md).

## Checks

Reproducible scenarios and validation commands are maintained in [QA.md](QA.md).
