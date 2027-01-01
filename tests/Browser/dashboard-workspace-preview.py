import json
import mimetypes
import os
from pathlib import Path
from urllib.parse import urlparse, parse_qs
from playwright.sync_api import sync_playwright, expect

root=Path.cwd()
fixtures=root/'storage/framework/testing/dashboard-workspace'
artifacts=Path(os.environ.get('HORUS_PREVIEW_OUTPUT', 'storage/framework/testing/dashboard-workspace-previews'))
artifacts.mkdir(exist_ok=True)
manifest=json.loads((root/'public/build/manifest.json').read_text())
app=manifest['resources/js/app.js']
styles=[manifest['resources/css/app.css']['file'],*app.get('css',[])]
style=''.join('<link rel="stylesheet" href="/build/'+f+'">' for f in dict.fromkeys(styles))
script='<script type="module" src="/build/'+app['file']+'"></script>'

def source(name):
 return (fixtures/(name+'.html')).read_text().replace('</head>',style+'</head>').replace('</body>',script+'</body>')

screens=0
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path=os.environ.get('CHROME_BIN') or None,args=['--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--no-zygote','--disable-setuid-sandbox','--no-proxy-server'])
 for name in ['admin-en','publisher-en','publisher-ar','admin-reports','publisher-reports-ar']:
  report='reports' in name
  for width,theme in [(w,t) for w in (320,390,1440) for t in ((None,) if report else ("light","dark"))]:
   page=browser.new_page(viewport={'width':width,'height':900},has_touch=width<500,service_workers='block')
   if width==320: page.emulate_media(reduced_motion='reduce')
   if theme: page.add_init_script(f'localStorage.setItem("hm:dashboard:theme","{theme}")')
   errors=[]
   page.on('pageerror',lambda err:errors.append(str(err)))
   def respond(route):
    url=urlparse(route.request.url)
    if url.path=='/preview': return route.fulfill(content_type='text/html',body=source(name))
    if url.path.startswith(('/assets/','/build/')):
     path=root/'public'/url.path[1:]
     if path.is_file():
      mime={'.js':'application/javascript','.woff2':'font/woff2'}.get(path.suffix,mimetypes.guess_type(path)[0] or 'application/octet-stream')
      return route.fulfill(content_type=mime,body=path.read_bytes())
    return route.fulfill(status=204)
   page.route('**/*',respond)
   page.goto('http://localhost/preview')
   page.evaluate('document.fonts.ready')
   expect(page.locator('#main-content')).to_be_visible()
   assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1'), (name,width,page.evaluate("Array.from(document.querySelectorAll('main *')).filter(e=>e.getBoundingClientRect().right>innerWidth+5&&(!e.closest('.table-wrap, .report-performance-table, .report-chart, .table-scroll'))).slice(0,10).map(e=>[e.className,e.getBoundingClientRect().right])"))
   if report:
    toolbar=page.locator('.workspace-report-controls').first
    expect(toolbar).to_be_visible()
    if 'publisher' in name: toolbar.locator('.publisher-date-picker summary').click()
    expect(toolbar.locator('input[name="from"]')).to_have_value('2026-10-27')
    expect(toolbar.locator('input[name="to"]')).to_have_value('2026-11-25')
    form=toolbar.locator('form').first
    assert form.get_attribute('method').lower()=='get'
    query=toolbar.locator('nav a').first.get_attribute('href')
    assert {'from','to'} <= set(parse_qs(urlparse(query).query)),query
   else:
    main=page.locator('.workspace-dashboard')
    expect(main).to_be_visible()
    expect(main.locator('.dashboard-scope-meta time')).to_have_count(2)
    scope=main.locator('.dashboard-scope-meta time').evaluate_all('(els)=>els.map(e=>e.dateTime)')
    assert scope==['2026-10-27','2026-11-25'],scope
    report_link=page.locator('.page-heading-actions a').first.get_attribute('href')
    assert parse_qs(urlparse(report_link).query)=={'from':['2026-10-27'],'to':['2026-11-25']},report_link
    expect(main.locator('.dashboard-kpis .dashboard-kpi-lead bdi')).to_have_text('$200.00' if name=='admin-en' else '$140.00')
    nav=main.locator('.command-page-nav')
    expect(nav).to_be_visible()
    nav.locator('a[href="#dashboard-settlement"]').click()
    assert urlparse(page.url).fragment=='dashboard-settlement'
    expect(main.locator('#dashboard-settlement')).to_be_focused()
    expect(page.locator('html')).to_have_attribute('data-hm-theme',theme)
    theme_styles=main.locator('.command-metrics').evaluate("""e=>{
     const style=getComputedStyle(e);
     const cols=['--command-ink','--command-surface','--command-muted','--command-primary','--command-warning','--command-success','--command-danger'];
     return cols.map(c=>style.getPropertyValue(c).trim());
    }""")
    def luminance(rgb):
     channels=[int(rgb[i:i+2],16)/255 for i in (1,3,5)]
     return sum(weight*(c/12.92 if c<=.04045 else ((c+.055)/1.055)**2.4) for weight,c in zip((.2126,.7152,.0722),channels))
    lums=list(map(luminance,theme_styles))
    surface=lums.pop(1)
    assert (surface>=.80 if theme=='light' else surface<=.10), (name,theme,theme_styles)
    assert all((max(x,surface)+.05)/(min(x,surface)+.05)>=4.5 for x in lums),theme_styles
    box=main.locator('.command-metrics').bounding_box()
    assert box['height']>=200, (name,width,box)
    if 'publisher' in name and width<500:
     # Measure both in the same frame, including during any anchor scrolling.
     gap=main.evaluate("(root)=>root.querySelector('.command-settlement').getBoundingClientRect().top-root.querySelector('.command-metrics').getBoundingClientRect().bottom")
     assert 0 <= gap < 25, (name,width,gap)
    if name=='admin-en' and width==1440:
     bounds=main.locator('.command-operator-rail').evaluate("(rail)=>[rail,...rail.children].map(e=>{const b=e.getBoundingClientRect();return {x:b.x,y:b.y,width:b.width,bottom:b.bottom}})")
     rail,attention,settle=bounds
     assert rail['width'] >= 300 and abs(settle['width']-rail['width']) < 2
     assert abs(attention['x']-settle['x']) < 2 and settle['y'] >= attention['bottom']
     assert main.locator('.command-settlement .kv-value').first.evaluate("(e)=>getComputedStyle(e).whiteSpace==='nowrap'")
     assert main.locator('.command-attention').evaluate("(e)=>e.scrollWidth<=e.clientWidth+1")
    if 'publisher' in name and width<500:
     # The contact stays clickable without overlapping the page or navigation tabs.
     dock=page.locator('.hm-whatsapp-contact').bounding_box()
     bottom=page.locator('.bottom-nav').bounding_box()
     assert dock['y']>=bottom['y'] and dock['height']>=44 and dock['width']>=44
     for tab in page.locator('.bottom-nav > *').all():
      target=tab.bounding_box()
      assert target['x']>=dock['x']+dock['width']-1 or dock['x']>=target['x']+target['width']-1,(name,width,target,dock)
    table=main.locator('.dashboard-data-table')
    expect(table.locator('th[scope="col"]')).to_have_count(5 if name=='admin-en' else 4)
    for th in table.locator('th[scope="col"]').all(): assert th.evaluate("(e)=>getComputedStyle(e).display !== 'none'")
    if width<500:
     assert table.locator('..').evaluate('(e) => e.scrollWidth>e.clientWidth')
    # Coverage links to a keyboard- and tap-operable chart. The fixture contains
    # one day with data and genuine gaps before and after it.
    coverage=main.locator('.reporting-days')
    expect(coverage.locator('[data-day-state]')).to_have_count(30)
    expect(coverage.locator('[data-day-state="missing"]')).to_have_count(29)
    assert coverage.locator('.reporting-days-plane').evaluate("(e)=>getComputedStyle(e).transformStyle==='preserve-3d'")
    if width==320:
     assert coverage.locator('.reporting-day').first.evaluate("(e)=>getComputedStyle(e).animationName==='none'")
    coverage.click()
    expect(main.locator('#dashboard-trend')).to_be_focused()
    chart=main.locator('[data-earnings-chart]')
    reading=chart.locator('[data-chart-reading]')
    daily='$200.00' if name=='admin-en' else '$140.00'
    expect(reading.locator('strong')).to_have_text(daily)
    expect(chart.locator('[data-chart-dot]')).to_be_visible()
    canvas=chart.locator('[data-chart-canvas]')
    canvas.press('Home')
    expect(reading.locator('time')).to_have_attribute('datetime','2026-10-27')
    expect(chart.locator('[data-chart-dot]')).to_be_hidden()
    expect(reading.locator('strong')).to_have_text('—')
    expect(chart.locator('[data-chart-previous]')).to_have_attribute('aria-disabled','true')
    canvas.press('End')
    expect(reading.locator('time')).to_have_attribute('datetime','2026-11-25')
    expect(chart.locator('[data-chart-next]')).to_have_attribute('aria-disabled','true')
    chart.locator('[data-chart-previous]').click()
    expect(reading.locator('time')).to_have_attribute('datetime','2026-11-24')
    chart.locator('[data-chart-latest]').click()
    expect(reading.locator('strong')).to_have_text(daily)
    assert chart.evaluate("(e)=>e.scrollWidth<=e.clientWidth+1")
    expect(main.locator('.earnings-chart-point')).to_have_count(1)
    expect(main.locator('.earnings-chart-point')).to_be_visible()
    details=main.locator('.dashboard-chart-data')
    expect(details).to_be_visible()
    details.locator('summary').focus()
    page.keyboard.press('Enter')
    expect(details.locator('tbody tr')).to_have_count(30)
    details.locator('summary').click()
    if 'publisher' in name:
     expect(main.locator('.dashboard-kpis .stat-value').nth(1)).to_have_text('—')
     expect(main.locator('.payments-balance bdi')).to_have_text('—')
    if width<500:
     toggle=page.locator('[data-nav-toggle]')
     toggle.click()
     expect(toggle).to_have_attribute('aria-expanded','true')
     finder=page.locator('[data-nav-filter]')
     finder.fill('there-is-no-match')
     expect(page.locator('[data-nav-filter-status]')).not_to_have_text('')
     expect(page.locator('[data-nav-empty]')).to_be_visible()
     finder.fill('')
     page.keyboard.press('Escape')
     expect(toggle).to_be_focused()
   if 'publisher-ar'==name or 'publisher-reports-ar'==name:
    assert page.locator('html').get_attribute('dir')=='rtl'
   assert not errors,(name,width,errors)
   page.evaluate('history.replaceState(null, "", location.pathname); document.activeElement.blur(); window.scrollTo({top:0,behavior:"instant"})')
   stem=f'{name}-{width}'+(f'-{theme}' if theme else '')
   page.screenshot(path=str(artifacts/f'{stem}.png'),full_page=True)
   if not report and width in [390,1440]:
    page.screenshot(path=str(artifacts/f'{stem}-first-screen.png'))
   screens+=1
   print(f'PASS {name} {width}px {theme or "default"}')
   page.close()
 print(f'{screens} authenticated-route fixture browser previews')
