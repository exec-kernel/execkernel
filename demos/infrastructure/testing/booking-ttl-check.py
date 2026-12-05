"""Observe real API storage TTL in a disposable short-TTL project, through the public BFF."""
import http.cookiejar
import json
import sys
import time
import urllib.error
import urllib.request

url=sys.argv[1]
client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def request(path,data=None,status=200):
    headers={"Origin":url}
    if data is not None:
        headers["Content-Type"]="application/json"
    req=urllib.request.Request(url+"/booking/api/"+path,
        data=None if data is None else json.dumps(data).encode(),headers=headers)
    try:
        with client.open(req,timeout=8) as r:
            assert r.status==status,(path,r.status,status)
            return json.load(r)
    except urllib.error.HTTPError as e:
        assert e.code==status,(path,e.code,status)
        return json.load(e)
w=request("workspace")
initial=request("case",{"serviceId":"oil-service","lang":"en"},201)["case"]
selected=request("case/next",{"caseId":initial["caseId"],"revision":initial["revision"],"edgeId":101,"slotId":"D3-0900","lang":"en"})["case"]
assert selected["state"]["nodeId"]==20
assert request("case")["case"]==selected
deadline=time.monotonic()+35
while True:
    result=request("case")
    if result["recovery"]=="case_reconciliation_required":
        assert result["case"] is None
        assert result["serverNow"]-selected["createdAt"]<120, "business session_age expired first"
        break
    assert result["recovery"] is None and result["case"]["revision"]==selected["revision"]
    assert time.monotonic()<deadline, "real API store TTL did not expire"
    time.sleep(0.8)
assert request("workspace")==w
assert request("case",{"serviceId":"oil-service","lang":"en"},409)["error"]=="case_exists"
assert request("case/next",{"caseId":selected["caseId"],"revision":selected["revision"],"edgeId":201,"lang":"en"},503)["error"]=="case_reconciliation_required"
assert request("inspection")["recovery"]=="case_reconciliation_required"
assert request("inspection")["provenance"]=="sdk-inspect"
fresh=request("workspace/reset",{})
assert fresh["workspaceId"]!=w["workspaceId"]
assert request("case")["case"] is None and request("case")["recovery"] is None
new=request("case",{"serviceId":"oil-service","lang":"en"},201)["case"]
assert new["caseId"]!=initial["caseId"] and new["state"]["nodeId"]==10
request("workspace/reset",{})
print("BOOKING_REAL_API_STORE_TTL_PASS")
