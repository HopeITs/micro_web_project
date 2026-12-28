// Fails when a page address or a live view in the code is missing from screens.md. Run from anywhere: node coverage.mjs
import {execSync} from 'node:child_process';import fs from 'node:fs';import path from 'node:path';import {fileURLToPath} from 'node:url';
const here=path.dirname(fileURLToPath(import.meta.url)),root=path.join(here,'../../..'),doc=fs.readFileSync(path.join(here,'screens.md'),'utf8');
const marks=[...doc.matchAll(/`([^`]+)`/g)].map(m=>m[1]),re=marks.map(m=>new RegExp('^'+m.replace(/[.]/g,'\\.').replace(/\*/g,'.*')+'$')),has=n=>re.some(r=>r.test(n));
const routes=JSON.parse(execSync('php artisan route:list --method=GET --json',{cwd:root,encoding:'utf8',maxBuffer:3e7,stdio:['ignore','pipe','ignore']})).filter(r=>r.uri.startsWith('{locale}'));
const missing=routes.filter(r=>r.name&&!has(r.name)).map(r=>'route '+r.name);
const unnamed=routes.filter(r=>!r.name).map(r=>r.uri);
const walk=d=>fs.readdirSync(d,{withFileTypes:true}).flatMap(e=>e.isDirectory()?walk(path.join(d,e.name)):[path.join(d,e.name)]);
const views=walk(path.join(root,'resources/views')).map(f=>path.relative(path.join(root,'resources/views'),f).replace(/\\/g,'/').replace('.blade.php',''));
// a page's own file that only holds a component is covered by that component; components by their name without the folder
for(const v of views){const n=v.replace(/^livewire\//,'');if(has(v)||has(n))continue;const s=fs.readFileSync(path.join(root,'resources/views',v+'.blade.php'),'utf8'),c=[...s.matchAll(/<livewire:([\w-]+)/g)].map(m=>m[1]);if(c.length&&c.every(k=>has(k)||has(k.replace(/-page$/,''))))continue;missing.push('view '+v)}
const names=new Set(routes.map(r=>r.name)),stale=marks.filter(m=>/^[a-z-]+(\.[a-z-]+)+$/.test(m)&&!names.has(m)&&!m.endsWith('.mjs')&&!m.endsWith('.md'));
console.log(routes.length+' addresses, '+views.length+' views; without a name (redirects): '+unnamed.join(', '));
if(stale.length)console.log('named here but not in the code: '+stale.join(', '));
console.log(missing.length?'MISSING:\n'+missing.join('\n'):'all covered');process.exit(missing.length||stale.length?1:0);
