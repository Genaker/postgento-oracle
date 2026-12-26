import glob,xml.etree.ElementTree as E,collections,re
R='/private/tmp/claude-503/s/402445252784/scratchpad/fork/'
C=collections.Counter(); T={}; X=[]
for f in glob.glob(R+'app/code/Magento/*/etc/db_schema.xml')+glob.glob(R+'vendor/*/*/etc/db_schema.xml'):
    for t in E.parse(f).getroot().findall('table'):
        d=T.setdefault(t.get('name'),{'c':{},'k':[]})
        for c in t.findall('column'): d['c'].setdefault(c.get('name'),{}).update({**c.attrib,'type':c.get('{http://www.w3.org/2001/XMLSchema-instance}type')})
        d['k']+= [(k.tag,k.get('{http://www.w3.org/2001/XMLSchema-instance}type'),k.get('indexType'),k.get('referenceId'),[c.get('name') for c in k.findall('column')],k.attrib) for k in list(t) if k.tag!='column']
print('tables',len(T),'columns',sum(len(d['c']) for d in T.values()))
for n,d in T.items():
    for c in d['c'].values():
        ty=c.get('type'); C[ty]+=1
        if ty in('varchar','text','mediumtext','longtext'):
            nn=c.get('nullable')=='false'; C['STR']+=1; C['STR not null']+=nn; C['STR not null default empty']+= nn and c.get('default')==''
            if ty=='varchar' and int(c.get('length') or 255)>4000: C['varchar>4000']+=1
    for k in d['k']:
        cols=[d['c'].get(x,{}) for x in k[4]]
        if any(x.get('type') in('text','mediumtext','longtext') for x in cols): C['key on text '+str(k[1] or k[2])]+=1
        if k[1] in('unique','primary') and any(x.get('type')=='varchar' for x in cols): C[k[1]+' key with varchar']+=1
        if k[1]=='foreign': C['foreign']+=1
print(dict(C.most_common()))
n=[t for t in T if len(t)>30]; print('table names over 30:',len(n),'longest',max(map(len,T)))
