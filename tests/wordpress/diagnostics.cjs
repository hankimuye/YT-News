/** Run only on the trusted, private fixture HTML from the tested WordPress build. No browser, network or OS clipboard. */
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const html = fs.readFileSync(process.argv[2], 'utf8');
const script = html.match(/<script>([\s\S]*?)<\/script>/)[1];
const content = html.match(/<textarea id="yt-news-report"[^>]*>([\s\S]*?)<\/textarea>/)[1].replace(/&quot;/g, '"');
const d = JSON.parse(content);
assert.deepEqual(Object.keys(d).sort(),['build','checks','format','recorded_utc']);
assert.equal(d.build,'1.0.0-rc.7');
assert.equal(d.checks.dispatch_inhibited,'ready');
assert.equal(d.checks.consent_test,'not_initialized');
assert.ok(Object.values(d.checks).every(v=>['ready','attention','not_initialized','not_checked'].includes(v)));
assert.ok(!content.match(/@|https?:|checkpoint|[a-f0-9]{32}/i));
console.log('PASS S20 Dutch report contains only expected build metadata and check results');
assert.match(html,/Diagnoserapport kopiëren/);
assert.match(html,/<details id="yt-news-diagnostic-details"[^>]*><summary>Diagnoserapport bekijken<\/summary>/);
console.log('PASS S25 Dutch button and manual report markup');
async function simulate(mode){
  let write=null, handler=null;
  const nodes = {
    'yt-news-copy':{hidden:true,addEventListener:(name,fn)=>{assert.equal(name,'click');handler=fn;}},
    'yt-news-report':{value:content,focus(){this.focused=true},select(){this.selected=true}},
    'yt-news-copied':{dataset:{ok:'done',manual:'manual'}},
    'yt-news-diagnostic-details':{open:false}
  };
  const navigator = mode==='missing'?{}:{clipboard:{writeText:async text=>{
    if(mode==='denied') throw Error('denied');
    write=text;
  }}};
  vm.runInNewContext(script,{document:{getElementById:id=>nodes[id]},navigator},{timeout:200});
  assert.equal(nodes['yt-news-copy'].hidden,false);
  assert.equal(write,null);
  await handler();
  assert.equal(write,mode==='granted'?content:null);
  assert.equal(nodes['yt-news-copied'].textContent,mode==='granted'?'done':'manual');
  assert.equal(nodes['yt-news-diagnostic-details'].open,mode!=='granted');
  if(mode!=='granted')assert.ok(nodes['yt-news-report'].focused&&nodes['yt-news-report'].selected);
  console.log('PASS S20 clipboard adapter '+mode);
}
(async()=>{for(const mode of ['granted','denied','missing'])await simulate(mode)})().catch(err=>{process.exitCode=1;console.error(err.message);});
