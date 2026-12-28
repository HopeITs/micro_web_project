// node build.mjs <output.html> : one self-contained file for publishing (fonts, logo, styles and scripts inlined).
import fs from 'node:fs';const R='../../../public/assets/',b=(f,m)=>`data:${m};base64,${fs.readFileSync(R+f).toString('base64')}`;
let h=fs.readFileSync('mockup.html','utf8'),c=fs.readFileSync('mockup.css','utf8').replace(/url\('[^']*fonts\/([^']+)'\)/g,(_,f)=>`url(${b('fonts/'+f,'font/woff2')})`),
 j=fs.readFileSync('app.js','utf8').replace('../../../public/assets/brand/micro-projects.svg',()=>b('brand/micro-projects.svg','image/svg+xml'));
for(const f of ['more.js','follow.js','screens.js'])h=h.replace(`<script src="${f}"></script>`,()=>`<script>${fs.readFileSync(f,'utf8')}</script>`);
h=h.replace('<link rel="stylesheet" href="mockup.css">',()=>`<style>${c}</style>`).replace('<script src="data.js"></script>',()=>`<script>${fs.readFileSync('data.js','utf8')}</script>`).replace('<script src="app.js"></script>',()=>`<script>${j}</script>`);
fs.writeFileSync(process.argv[2],h);console.log(Math.round(h.length/1024)+' KB');
