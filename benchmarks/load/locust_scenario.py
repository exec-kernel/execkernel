"""Explicit isolated scenario load, using the same fixture plan as k6."""
from locust import HttpUser, task, between
from locust.exception import StopUser
from pathlib import Path
import json
import os
import re
import uuid

PLAN = json.loads(Path(__file__).with_name("scenarios.json").read_text())
RUN_ID = os.getenv("EXECKERNEL_RUN_ID", "")
SCENARIO = os.getenv("EXECKERNEL_SCENARIO", "S1")
MODE = os.getenv("EXECKERNEL_LOAD_MODE", "root_step")
MAX_TEXT = os.getenv("EXECKERNEL_SESSIONS_PER_VU", "5")
if (os.getenv("EXECKERNEL_BENCH_ACK") != "isolated"
        or not re.fullmatch(r"[A-Za-z0-9_-]{1,48}", RUN_ID)
        or PLAN["schema"] != "execkernel.load-plan.v1"
        or SCENARIO not in PLAN["scenarios"]
        or MODE not in ("root_step", "persisted_path")
        or (SCENARIO == "S5" and MODE != "persisted_path")
        or not re.fullmatch(r"[1-9][0-9]{0,2}", MAX_TEXT)
        or int(MAX_TEXT) > 100):
    raise ValueError("Require explicit isolated benchmark configuration")

GRAPH = PLAN["scenarios"][SCENARIO]
STEPS = GRAPH["steps"] if MODE == "persisted_path" else GRAPH["steps"][:1]


class ExecKernelUser(HttpUser):
    wait_time = between(0.1, 0.2)

    def on_start(self):
        if not re.fullmatch(r"http://(?:127\.0\.0\.1|localhost):[0-9]{1,5}", self.host or ""):
            raise StopUser()
        self.user_id = uuid.uuid4().hex
        self.iteration = 0

    @task
    def navigate(self):
        if self.iteration >= int(MAX_TEXT):
            raise StopUser()
        self.iteration += 1
        sid = f"{RUN_ID}-{self.user_id}-{self.iteration}"
        history = []
        for step in STEPS:
            history.append(step["edge_id"])
            payload = {"scenario": SCENARIO, "session": sid, "edge": step["edge_id"], "lang": "es",
                       "persist": MODE == "persisted_path", "timestamp": step["timestamp"]}
            with self.client.post("/execkernel/next", json=payload, catch_response=True,
                                  timeout=5, allow_redirects=False) as response:
                try:
                    body = response.json()
                    session = body["session"]
                    valid = (response.status_code == 200 and session["graph_code"] == GRAPH["graph_code"]
                             and session["current_node"] == step["to"] and body["payload"]["type"] == step["type"]
                             and session["history"]["edges"] == history)
                except (ValueError, TypeError, KeyError):
                    valid = False
                if not valid:
                    response.failure("Invalid scenario response")
                    return
                response.success()
