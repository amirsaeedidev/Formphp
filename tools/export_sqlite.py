#!/usr/bin/env python3
"""Offline conversion ONLY. Never run in production. Uses Python standard library.
Creates a consistent SQLite backup first, then a data-only cPanel import archive.
Unknown tables/columns/version abort instead of silently omitting data.
"""
import argparse,sqlite3,pathlib,json,hashlib,base64,datetime
p=argparse.ArgumentParser();p.add_argument('source');p.add_argument('output');p.add_argument('--snapshot',required=True);a=p.parse_args()
src=pathlib.Path(a.source).resolve();out=pathlib.Path(a.output);snap=pathlib.Path(a.snapshot).resolve()
if not src.is_file() or out.exists() or snap.exists():raise SystemExit('Source missing or output/snapshot already exists; refusing overwrite.')
out.parent.mkdir(parents=True,exist_ok=True);snap.parent.mkdir(parents=True,exist_ok=True)
c=sqlite3.connect(src.as_uri()+'?mode=ro',uri=True);d=sqlite3.connect(snap);c.backup(d);c.close();d.close();snap.chmod(0o600)
c=sqlite3.connect(snap.as_uri()+'?mode=ro',uri=True)
assert c.execute('pragma integrity_check').fetchall()==[('ok',)],'integrity_check failed'
assert not c.execute('pragma foreign_key_check').fetchall(),'foreign keys failed'
assert c.execute('select max(version) from schema_migrations').fetchone()[0]==16,'Only schema 16 supported; never auto-delete legacy data'
spec=json.loads((pathlib.Path(__file__).resolve().parents[1]/'database/archive-schema.json').read_text())
tables=[r[0] for r in c.execute("select name from sqlite_master where type='table' and name not like 'sqlite_%' order by name")]
assert tables==list(spec),'Unknown/missing tables: manual schema review required'
assert not c.execute("select name from sqlite_master where type in ('view','trigger')").fetchall(),'Views/triggers require manual review'
seq=dict(c.execute('select name,seq from sqlite_sequence'));header={'format':'booking-data-v1','schema_version':16,'created_at':datetime.datetime.now(datetime.timezone.utc).isoformat(),'tables':{}}
for t,s in spec.items():
 cols=[r[1] for r in c.execute(f'pragma table_info("{t}")')];assert cols==s['columns'],f'Unexpected columns {t}'
 header['tables'][t]={'columns':cols,'count':c.execute(f'select count(*) from "{t}"').fetchone()[0],'sequence':seq.get(t,0)}
j=lambda x:json.dumps(x,separators=(',',':'),ensure_ascii=True)+'\n'
h=hashlib.sha256();fingerprints={}
with out.open('xb') as f:
 out.chmod(0o600)
 def put(x):
  b=j(x).encode();f.write(b);h.update(b)
 put(header)
 for t,s in spec.items():
  th=hashlib.sha256();count=0
  cols=','.join('"'+col+'"' for col in s['columns']);order=','.join('"'+col+'"' for col in s['primary_key'])
  for row in c.execute(f'SELECT {cols} FROM "{t}" ORDER BY {order}'):
   vals=[None if v is None else base64.b64encode(v if isinstance(v,bytes) else str(v).encode()).decode() for v in row]
   put({'table':t,'values':vals});th.update(j(vals).encode());count+=1
  fingerprints[t]={'count':count,'sha256':th.hexdigest()}
 f.write(j({'sha256':h.hexdigest()}).encode())
report={'snapshot_sha256':hashlib.sha256(snap.read_bytes()).hexdigest(),'archive_sha256':hashlib.sha256(out.read_bytes()).hexdigest(),'tables':fingerprints}
out.with_suffix('.manifest.json').write_text(json.dumps(report,indent=2)+'\n');print(json.dumps({'tables':{k:v['count'] for k,v in fingerprints.items()},'total_rows':sum(v['count'] for v in fingerprints.values())},indent=2))
