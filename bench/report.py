#!/usr/bin/env python3
"""Gera a tabela do benchmark (markdown) a partir de um ou mais resumos do k6.
Com vários arquivos (repetições), usa a MEDIANA de cada métrica.

    python3 bench/report.py bench/results/catalog-db5ms-run*.json
"""
import json
import statistics
import sys

DURATION_S = 20.0  # duração de cada cenário (DURATION no catalog.js)

runs = [json.load(open(f))["metrics"] for f in sys.argv[1:]]
rows = [
    ("Página /events (HTML)", "pagina_sem_cache", "pagina_com_cache"),
    ("API lista (60 eventos)", "api_lista_sem_cache", "api_lista_com_cache"),
    ("API detalhe", "api_detalhe_sem_cache", "api_detalhe_com_cache"),
]


def metric(name, scenario, stat):
    values = []
    for data in runs:
        v = data[f"{name}{{cenario:{scenario}}}"]["values"]
        # o "rate" do k6 divide pela duração do teste INTEIRO; queremos por cenário
        values.append(v["count"] / DURATION_S if (name == "http_reqs" and stat == "rate") else v[stat])
    return statistics.median(values)


print(f"_Mediana de {len(runs)} execução(ões); 20 usuários virtuais, 20 s por cenário._\n")
print("| Endpoint | Cenário | Req/s | p50 (ms) | p95 (ms) | p99 (ms) | Consultas MySQL/req | Cache HIT |")
print("|---|---|---:|---:|---:|---:|---:|---:|")
for label, no, yes in rows:
    for scenario, kind in ((no, "sem cache"), (yes, "**com cache**")):
        print(
            f"| {label} | {kind} "
            f"| {metric('http_reqs', scenario, 'rate'):.0f} "
            f"| {metric('http_req_duration', scenario, 'p(50)'):.1f} "
            f"| {metric('http_req_duration', scenario, 'p(95)'):.1f} "
            f"| {metric('http_req_duration', scenario, 'p(99)'):.1f} "
            f"| {metric('db_queries', scenario, 'avg'):.2f} "
            f"| {metric('cache_hit', scenario, 'rate') * 100:.0f}% |"
        )
    rps = metric("http_reqs", yes, "rate") / metric("http_reqs", no, "rate")
    p50 = metric("http_req_duration", yes, "p(50)") / metric("http_req_duration", no, "p(50)") - 1  # negativo = mais rápido
    print(f"| {label} | **ganho** | **{rps:.1f}x** | **{p50 * 100:+.0f}%** | | | | |")
