"""Fresh-install HTTP smoke test. Use only a disposable test database."""
import datetime as dt
import http.cookiejar
import json
import re
import urllib.error
import urllib.parse
import urllib.request
from decimal import Decimal

BASE = 'http://127.0.0.1:8080/'
def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def req(c, path, fields=None):
    body = urllib.parse.urlencode(fields).encode() if fields is not None else None
    try:
        with c.open(BASE + path, data=body, timeout=30) as r:
            return r.status, r.read().decode(), r.geturl()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode(), e.geturl()
def hidden(html, name):
    m = re.search(r'name="' + re.escape(name) + r'"[^>]*value="([^"]*)"', html)
    assert m, f'missing {name}'
    return m.group(1)
def json_req(c, path, fields=None, ok=True):
    status, raw, _ = req(c, path, fields)
    data = json.loads(raw)
    assert bool(data.get('ok')) is ok, (status, data)
    return data
a=client()
r, h, _=req(a,'setup.php')
assert r==200
r,h,_=req(a,'setup.php',{'csrf':hidden(h,'csrf'),'setup_key':'CI-only-random-key-1234567890123456789',
    'username':'testadmin','password':'Test-only-strong-password-2026','confirm_password':'Test-only-strong-password-2026'})
assert r==200 and 'Installation complete' in h,h
r,h,_=req(a,'admin.php')
r,h,_=req(a,'admin.php',{'csrf':hidden(h,'csrf'),'username':'testadmin','password':'Test-only-strong-password-2026'})
assert r==200 and 'Open scorekeeper submissions' in h,h
csrf=hidden(h,'csrf')
ids=[]
for name in ['Alex','Bailey','Casey','Drew']:
    ids.append(json_req(a,'admin.manage.php',{'action':'golfers_save','csrf':csrf,'first_name':name,'last_name':'Test','active':'1','email':'','phone':'','dupont_tee':'White'})['id'])
assert len(set(ids))==4
today=dt.date.today()
day=lambda offset: (today-dt.timedelta(days=offset)).isoformat()
def pdata(team, players, holes, points, ctp=True):
    fields={}
    for i,(gid,length,score) in enumerate(zip(players,holes,points)):
        prefix=f'teams[{team}][players][{i}]'
        for k,v in {'golfer_id':gid,'holes':length,'tee_used':'White','quota':'20','points':score,'medal':'80','birdies':'4','ctp_paid':int(ctp)}.items():
            fields[f'{prefix}[{k}]']=v
    return fields
def header(date, token='', csrf_token=csrf, event_id=0, revision=0):
    return {'csrf':csrf_token,'token':token,'play_date':date,'course':'Course A','game_type':'stableford','ctp_played':'1','notes':'Smoke test','event_id':event_id,'revision':revision}
# Issue team links and use an independent browser session per scorekeeper.
links=[]
for team in (1,2):
    f=header(day(4)); f.update(action='issue_link',team_number=team)
    links.append(json_req(a,'save_event.php',f))
eid=links[0]['event_id']; assert eid==links[1]['event_id']
for n,link in enumerate(links,1):
    scorer=client()
    r,h,_=req(scorer,link['path']); assert r==200
    token=hidden(h,'token')
    f=header(day(4),token,hidden(h,'csrf'))
    players=ids[(n-1)*2:n*2]; holes=[18,14] if n==1 else [18,18]
    points=[25,20] if n==1 else [18,17]
    f.update(pdata(n,players,holes,points)); f[f'teams[{n}][ctp_nominations][4]']=players[0]
    response=json_req(scorer,'save_event.php',f)
    r,h,_=req(scorer,response['report_url'])
    assert r==200 and 'Scores Successfully Submitted' in h and 'Edit Team Scores' in h
    # Correcting a submission before finalization is allowed.
    if n==1:
        f.update(pdata(n,players,holes,[26,20]))
        json_req(scorer,'save_event.php',f)
# Unauthenticated users can't see admin API/report data.
assert req(client(),'admin.manage.php?action=events_list')[0]==403
r,h,_=req(a,f'event_entry.php?event_id={eid}');rev=hidden(h,'revision')
f=header(day(4),csrf_token=hidden(h,'csrf'),event_id=eid,revision=rev)
f.update(pdata(1,ids[:2],[18,14],[26,20]));f.update(pdata(2,ids[2:],[18,18],[18,17]));f['ctp_winners[4]']=ids[0]
first=json_req(a,'save_event.php',f)
assert first['event_id']==eid and req(a,first['report_url'])[0]==200
def balances():
    return {int(r['id']):Decimal(r['total_winnings']) for r in json_req(a,'admin.manage.php?action=golfers_list')['rows']}
before=balances()
assert sum(before.values())==0 and before[ids[0]]>0 and before[ids[2]]<0,before
# Finalize a later event and then safely remove the earlier one.
f=header(day(3));f.update(pdata(1,ids[:2],[18,18],[15,15]));f.update(pdata(2,ids[2:],[18,18],[25,25]));second=json_req(a,'save_event.php',f)
both=balances()
json_req(a,'admin.manage.php',{'action':'events_delete','csrf':csrf,'id':eid,'confirm':'DELETE'})
after=balances()
assert all(after[i]==both[i]-before[i] for i in ids),(before,both,after)
assert sum(after.values())==0 and after[ids[2]]>0
# Season reset: preserve the event and closing balances, zero current balance.
r,h,_=req(a,'season_reset.php'); assert r==200
r,h,_=req(a,'season_reset.php',{'csrf':hidden(h,'csrf'),'preview':hidden(h,'preview'),'date':day(2),'confirm':'RESET'})
assert r==200 and 'Reset completed' in h,h
assert all(x==0 for x in balances().values())
assert req(a,second['report_url'])[0]==200
json_req(a,'admin.manage.php',{'action':'events_delete','csrf':csrf,'id':second['event_id'],'confirm':'DELETE'},ok=False)
# Closed-date entries are blocked, new season calculations start at zero.
f=header(day(2));f.update(pdata(1,ids[:2],[18,18],[20,20]));f.update(pdata(2,ids[2:],[18,18],[25,25]))
json_req(a,'save_event.php',f,ok=False)
f['play_date']=day(1)
third=json_req(a,'save_event.php',f)
assert balances()==after,(balances(),after)
for page in ['index.php','results.php','statistics.php','treasurer.report.php','team_predictor.php','tees_admin.php','admin.manage.php']:
    status,body,_=req(a,page); assert status==200 and 'Fatal error' not in body,(page,status)
print('Fresh-install, submission, CTP, accounting deletion, season reset and report smoke tests passed.')
