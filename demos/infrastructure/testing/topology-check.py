"""Inspect only the disposable Compose project; prove the private listener is not exposed."""
import json
import subprocess
import sys
import urllib.request
import urllib.error

project, public_url = sys.argv[1:]
dc = ["docker", "compose", "-p", project]

def cmd(*args):
    return subprocess.check_output([*dc, *args], text=True)

services = {"showcase-web","showcase-php","showcase-node","execkernel-api"}
assert set(cmd("config","--services").split()) == services
assert set(cmd("ps","--services","--status","running").split()) == services
ids = cmd("ps","-a","-q").split()
assert len(ids) == 4
inspect = json.loads(subprocess.check_output(["docker","inspect",*ids],text=True))
by_name = {c["Config"]["Labels"]["com.docker.compose.service"]:c for c in inspect}
for name,c in by_name.items():
    assert c["State"]["Health"]["Status"] == "healthy", name
    bound = c["HostConfig"]["PortBindings"] or {}
    assert set(bound) == ({"8080/tcp"} if name == "showcase-web" else set()), name
    if name == "showcase-web":
        assert all(p["HostIp"] == "127.0.0.1" for p in bound["8080/tcp"])
    mounts = {m["Destination"]:m for m in c["Mounts"]}
    if name in {"showcase-node","execkernel-api"}:
        assert not mounts["/run/showcase"]["RW"]
    elif name == "showcase-php":
        assert "/run/showcase" not in mounts
    else:
        assert mounts["/run/showcase"]["RW"]
web = by_name["showcase-web"]
networks = web["NetworkSettings"]["Networks"]
engine_ip = networks[project+"_engine-http"]["IPAddress"]
config = cmd("exec","-T","showcase-web","cat","/tmp/showcase.conf")
assert f"listen {engine_ip}:8081;" in config
assert "listen 8081;" not in config and "listen 0.0.0.0:8081;" not in config
# Probe the gateway via its PHP-side interface. The private socket must not accept it.
cmd("exec","-T","showcase-php","php","-r","exit(@fsockopen('showcase-web',8081,$e,$s,2)===false?0:1);")
# PHP has no route to the engine FPM network or its token volume; Node has no direct FPM route.
assert set(by_name["showcase-php"]["NetworkSettings"]["Networks"]) == {project+"_php-app"}
assert set(by_name["showcase-node"]["NetworkSettings"]["Networks"]) == {project+"_node-app",project+"_engine-http"}
assert set(by_name["execkernel-api"]["NetworkSettings"]["Networks"]) == {project+"_engine-fpm"}
# A03 receiver ingress is bound to the existing PHP-only network, never
# the engine or public interface. The receiver is an internal Node route.
webhook_ip = networks[project+"_php-app"]["IPAddress"]
assert f"listen {webhook_ip}:8082;" in config
assert "listen 8082;" not in config and "listen 0.0.0.0:8082;" not in config
cmd("exec","-T","showcase-php","php","-r","exit(@fsockopen('showcase-webhook-http',8082,$e,$s,2)===false?1:0);")
cmd("exec","-T","showcase-node","node","-e","const s=require('net').connect(8082,'showcase-engine-http');s.setTimeout(2000);s.on('connect',()=>{s.destroy();process.exit(1)});s.on('error',()=>process.exit(0));s.on('timeout',()=>{s.destroy();process.exit(0)})")
cmd("exec","-T","execkernel-api","php","-r","exit(@fsockopen('showcase-web',8082,$e,$s,2)===false?0:1);")
# Receiver rejects malformed input via the real PHP-side HTTP socket.
cmd("exec","-T","showcase-php","php","-r","$c=curl_init('http://showcase-webhook-http:8082/webhook/receive');curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>'{}',CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT_MS=>3000]);curl_exec($c);exit(curl_getinfo($c,CURLINFO_RESPONSE_CODE)===422?0:1);")
print("A03_PRIVATE_RECEIVER_BOUNDARY_PASS")
for path in ["/execkernel","/execkernel/session/start","/execkernel/graph/inspect","/returns/api/execkernel/session/start","/internal/metrics","/webhook/receive","/__webhook-lab/receive","/webhook-lab/api/receive"]:
    try:
        urllib.request.urlopen(public_url+path,timeout=4)
        raise AssertionError("Public engine route reachable: "+path)
    except urllib.error.HTTPError as err:
        assert err.code == 404, (path,err.code)
print("EXACTLY_FOUR_CONTAINERS_PASS")
print("PRIVATE_LISTENER_ISOLATION_PASS")
