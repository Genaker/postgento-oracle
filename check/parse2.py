import re,json,collections
B='/private/tmp/claude-503/s/402445252784/scratchpad/oracle/probe/'
cols=json.load(open(B+'cols.json')); T={}
for c in cols: T.setdefault(c['t'],[]).append(c)
ddl=[]
def ty(c):
    y=c['y']
    if y in('int2',):return 'number(5)'
    if y=='int4':return 'number(10)'
    if y=='int8':return 'number(20)'
    if y=='numeric':return f"number({c['p']},{c['s']})" if c['p'] else 'number'
    if y in('float8','float4'):return 'binary_double'
    if y=='bool':return 'number(1)'
    if y in('timestamp','timestamptz'):return 'timestamp(0)'
    if y=='date':return 'date'
    if y=='citext':return 'varchar2(255 char) collate binary_ci'
    if y in('varchar','bpchar'):
        l=c['l'] or 32767; return f"varchar2({l} char)" if l<8000 else 'varchar2(32767)'
    if y=='text':return 'varchar2(32767)'
    if y=='bytea':return 'blob'
    if y in('jsonb','json'):return 'json'
    return 'varchar2(4000)'
for t,cs in T.items(): ddl.append(f'create table "{t}" ('+', '.join(f'"{c["c"]}" '+ty(c) for c in cs)+')')
names=set(re.findall(r'"(\w+)"',open(B+'shop.log',errors='replace').read()))
for n in sorted(names):
    if n not in T and re.search(r'(_tmp|_temp|_replica)$|^transit_',n):
        b=re.sub(r'^transit_','',n); b=re.sub(r'(_tmp|_temp|_replica)$','',b); c=[x for x in (b,b+'_replica',b+'_idx',re.sub(r'_store\d+$','',b)) if x in T]
        if c: ddl.append(f'create table "{n}" as select * from "{c[0]}" where 1=0')
json.dump(ddl,open(B+'ddl.json','w'))
known={c['c'] for c in cols}|set(T)
log=open(B+'shop.log',errors='replace').read()
ent=re.split(r'(?m)^(?=\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)',log); Q=collections.Counter(); R={}
tok=re.compile(r"""'(?:[^']|'')*'|"(?:[^"]|"")*"|::\s*\w+(?:\s+varying|\s+without time zone)?(?:\(\d+(?:,\d+)?\))?(?:\[\])?|\$\d+|\d+(?:\.\d+)?|[A-Za-z_][A-Za-z_0-9]*|<=|>=|<>|!=|\|\||->>|->|\s+|.""",re.S)
for e in ent:
    m=re.match(r'\S+ \S+ \S+ \[\d+\] LOG:  duration: [\d.]+ ms  (?:statement|execute [^:]*|parse[^:]*|bind[^:]*): (.*)',e,re.S)
    if not m: continue
    if '  parse ' in e[:90] or '  bind ' in e[:90]: continue
    q=m.group(1).strip()
    if not re.match(r'(select|insert|update|delete|with|\()',q,re.I) or re.search(r'pg_|information_schema|to_reg|bm25|<@>|<=>|pgsearch|current_schema',q): continue
    n=re.sub(r"'(?:[^']|'')*'|\$\d+",'?',q); n=re.sub(r'(?<![\w"])\d+(\.\d+)?','?',n); n=re.sub(r'\?(\s*,\s*\?)+','?+',n); n=re.sub(r'(\(\?\+?\)\s*,\s*)+\(\?\+?\)','(?+)',n)
    Q[n]+=1; R.setdefault(n,q)
KW=set('select from where and or not in is null like between join left right inner outer cross on as group by having order asc desc limit offset union all distinct case when then else end insert into values update set delete exists with recursive for skip locked interval escape conflict do nothing excluded returning ilike using any array true false current_timestamp cast filter over partition only'.split())
def tr(q):
    k=[t for t in tok.findall(q)]; al=set(known); notes=set()
    for i,t in enumerate(k):
        if t[0]=='"': al.add(t[1:-1])
    w=[t for t in k if not t.isspace()]
    for i,t in enumerate(w):
        if i and w[i-1].lower()=='as' and re.match(r'[A-Za-z_]\w*$',t): al.add(t)
        if i>1 and re.match(r'[A-Za-z_]\w*$',t) and i+1<len(w) and w[i+1]=='.' : al.add(t)
    out=[];st=[None];lim=off=None; i=0
    while i<len(w):
        t=w[i]; l=t.lower()
        if t.startswith('::'):
            notes.add('cast'); y=t[2:].strip().lower()
            if re.match('text|varchar|character|citext',y) and out:
                j=len(out)-1
                if out[j]==')':
                    d=0
                    while j>=0:
                        d+= (out[j]==')')-(out[j]=='(')
                        if d==0: break
                        j-=1
                    if j>0 and re.match(r'[A-Za-z_]\w*$',out[j-1]) and out[j-1].lower() not in KW: j-=1
                else:
                    while j>=2 and out[j-1]=='.': j-=2
                out.insert(j,'to_char('); out.append(')')
            i+=1; continue
        if l=='returning': out+=['returning','"'+w[i+1].strip('"')+'"','into :rid']; notes.add('RETURNING'); i=len(w); continue
        if l=='ctid': out.append('rowid'); notes.add('ctid'); i+=1; continue
        if l=='on' and i+1<len(w) and w[i+1].lower()=='conflict': notes.add('UPSERT'); i=len(w); continue
        if t==';' : i+=1; continue
        if t=='(' : st.append(None); out.append(t); i+=1; continue
        if t==')' :
            if len(st)>1: st.pop()
            out.append(t); i+=1; continue
        if l in('from','join','update','into'): st[-1]='F'
        elif l in('select','where','on','group','order','set','having','values','limit','using'): st[-1]='S'
        elif t==',' and False: pass
        if l=='as' and st[-1]=='F': notes.add('AS'); i+=1; continue
        if l=='limit': notes.add('LIMIT'); lim=w[i+1]; i+=2; 
        elif l=='offset': off=w[i+1]; i+=2
        else:
            if l in('true','false'): out.append(t)
            elif t[0]=='$': out.append(':b'+t[1:])
            elif re.match(r'[A-Za-z_]\w*$',t) and l not in KW and t in al and not(i+1<len(w) and w[i+1]=='('): out.append('"'+t+'"'); notes.add('quote')
            elif l=='ilike': out.append('LIKE'); notes.add('ILIKE')
            elif l=='recursive': pass
            else: out.append(t)
            i+=1; 
            if not(lim or off): continue
        nx=w[i].lower() if i<len(w) else ''
        if (lim or off) and nx not in('offset','limit'):
            out.append((f'offset {off.replace("$",":b") if off else 0} rows ')+(f'fetch next {lim.replace("$",":b")} rows only' if lim else '')); lim=off=None
    return ' '.join(out),notes
res=[];N=collections.Counter()
for n,c in Q.most_common():
    s,no=tr(R[n]); res.append({'o':R[n],'s':s,'c':c}); N.update(no)
json.dump(res,open(B+'corpus.json','w'))
print(len(T),'tables;',sum(Q.values()),'queries,',len(Q),'different;',collections.Counter(n.split()[0].lower() for n in Q)); print('translated:',dict(N))
