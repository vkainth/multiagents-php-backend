const puppeteer=require('puppeteer-core');
const fs=require('fs');
(async()=>{
 const br=await puppeteer.launch({executablePath:'/usr/bin/chromium-browser',
   args:['--no-sandbox','--disable-gpu','--ignore-certificate-errors']});
 const p=await br.newPage();
 await p.setUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140.0.0.0 Safari/537.36');
 await p.goto('https://newhomesregistry.bchousing.org/LicenceRegistry/LicenceSearch?LicType=Any&Loc=Any+Location&Area=Any&LicStat=All',
   {waitUntil:'networkidle2',timeout:180000});
 const rows=await p.evaluate(()=>[...document.querySelectorAll('a[href="javascript:void(0)"]')]
   .map(a=>(a.textContent||'').trim())
   .map(t=>{const m=t.match(/^(\d{3,7})\s+(.*)$/s); return m?{licence_no:m[1],name:m[2].trim().replace(/\s+/g,' ')}:null;})
   .filter(Boolean));
 fs.writeFileSync('/out/registry_index.json', JSON.stringify(rows));
 console.log('  indexed '+rows.length+' licensees');
 await br.close();
})();
