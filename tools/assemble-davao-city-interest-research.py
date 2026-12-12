from pathlib import Path
import json,re,sqlite3,csv,unicodedata,hashlib,collections
OUT=Path('outputs/davao-city-interest-research-2026-12-12')
CATS=['Beach & Island','Nature & Adventure','Cultural Heritage','Wildlife','Food Tourism','Shopping & Souvenirs','Hiking & Trekking','Relaxation & Wellness']
def normal(s):return re.sub('[^a-z0-9]','',unicodedata.normalize('NFKD',s).encode('ascii','ignore').decode().lower().replace('&','and'))
c=sqlite3.connect('file:database/database.sqlite?mode=ro',uri=True);existing=[]
for t in ['destinations','accommodations','restaurants','souvenir_centers']:
 for i,n in c.execute('select id,name from '+t):existing.append((t,i,n,normal(n.replace('[SAMPLE]',''))))
def matches(n):
 k=normal(n)
 return [f'{t}:{i} {v}' for t,i,v,z in existing if z==k or (min(len(z),len(k))>=11 and (k.startswith(z) or z.startswith(k)))]
rows=[]
def add(name,cat,location,info,source,coord='Not confirmed',status='New research lead; not import-ready',source_type='Published source',extra=''):
 m=matches(name)
 rows.append(dict(name=name,category=cat,location=location or 'Not confirmed',coordinates=coord,coordinate_status='Mapped reference; exact entrance not confirmed'if coord!='Not confirmed'else 'Not confirmed',basic_information=info,source=source,source_type=source_type,checked_on='2026-12-12',review_status='Existing identity or alias; do not add again'if m else status,existing_match='; '.join(m),verification_needed=extra or 'Current operation, public access, exact coordinates and matching real photo.',opening_hours='Not confirmed',visit_duration='Not confirmed',entrance_fee='Not confirmed',dot_accreditation='Not confirmed',photo_status='Not reviewed',import_ready='No'))
manual=[
('Bonguyan Beach Resort','Beach & Island','Matina Aplaya, Davao City','Beachfront venue listed in current local directories. Check current access and coastal-road swimming restrictions.','https://davaostart.com/business/bonguyan-beach-resort/','7.04133, 125.58057'),
('Times Beach','Beach & Island','Matina Aplaya, Davao City','Named coastal recreation area; this is a shoreline area, not a confirmed swimming beach.','https://sp.davaocity.gov.ph/wp-content/uploads/2025/11/13th-Regular-Session-on-October-7-2025-2.pdf'),
('Liberty Beach Resort','Beach & Island','Matina Aplaya, Davao City','Named in government marine-water monitoring documents; current tourist operation is unconfirmed.','https://r11.emb.gov.ph/wp-content/uploads/2024/04/Draft-EPRMP-2024.pdf'),
('Casa Brisa Forest Resort','Nature & Adventure','Marilog District, Davao City','Forest resort with an operator website; confirm day visits instead of assuming room bookings include walk-in access.','https://casabrisaresort.com/'),
("New Year's Peak Mountain Resort",'Nature & Adventure','Datu Salumay, Marilog District, Davao City','Highland resort whose website advertises day visits and accommodation. Verify the exact entrance and current terms.','https://newyearspeakmountainresort.com/'),
('ClaudMaru Rainforest','Nature & Adventure','Marahan, Marilog District, Davao City','Forest recreation venue documented in visitor videos. Current operating details remain unconfirmed.','https://www.youtube.com/watch?v=OnDgDWAAUJc'),
('Mantubag Falls','Nature & Adventure','Sitio Maluan, Marilog District, Davao City','Waterfall destination documented in a 2020 visit account; current access and route permission need verification.','https://lakingdavao.wordpress.com/2020/10/26/mantubag-falls-the-newest-waterfalls-in-davao-city/'),
('SeaClouds Mountain View Resort','Nature & Adventure','Datu Salumay, Marilog District, Davao City','Mountain resort documented with day visits; do not treat older posted rates as current.','https://www.youtube.com/watch?v=mSge7I2YvJY','7.476782, 125.282562'),
('Casuga Farm View Resort','Nature & Adventure','Malagos, Baguio District, Davao City','Farm resort referenced in local reporting; exact day-visitor services and current hours need confirmation.','https://www.sunstar.com.ph/davao/feature/helping-farmers-farm-live-sustainably','7.17538, 125.420782'),
("Karl's Nature Resort",'Nature & Adventure','Baracatan area, Toril, Davao City','Operator page describes a nature resort. Verify current day access and exact entrance before import.','https://www.glotels.com/PH/Davao-City/108480865204587/Karl%27s-Nature-Resort','7.007968, 125.375781'),
('Dumandan Greenfields Diversified Farm','Nature & Adventure','Baguio District, Davao City','Agricultural learning farm documented in farm-tourism research. Visits should be arranged; walk-in access is unconfirmed.','https://ijrp.sfo3.cdn.digitaloceanspaces.com/pubjournal/1746/100701220211745.pdf'),
('Jamelle Gardens','Nature & Adventure','Eden, Toril, Davao City','Garden dining venue mentioned in local business reporting; current operations require confirmation.','https://edgedavao.net/special-supplement/2021/08/a-year-of-innovation/'),
('Goldies Inland Resort','Nature & Adventure','Davao City; exact address Not confirmed','Listed in the Davao Tourist Passport directory; address and visitor arrangements still need verification.','https://davaotouristapp.com/'),
('Catigan Mountain Breeze Resort','Nature & Adventure','Catigan, Toril, Davao City','Tourist-passport resort lead; compare with Catigan Mountain Resort before treating the names as separate businesses.','https://davaotouristapp.com/'),
('National Bird Breeding Sanctuary','Wildlife','Eden, Toril, Davao City','Philippine eagle conservation breeding facility, also called PECBS. Public tourism access is not established.','https://pia.gov.ph/features/conservation-breeding-sanctuary-a-wing-of-hope-for-the-philippine-eagle/'),
('Barangay Eden birding trail','Wildlife','Eden, Toril, Davao City','Wild Bird Club describes a birding area on the slopes of Mount Talomo. This is a route lead, not a confirmed walk-in attraction.','https://ebonph.wordpress.com/2012/11/01/featured-birding-site-barangay-eden/'),
('Khilakobah Falls trail','Hiking & Trekking','Sitio Namnam, Marilog District, Davao City','Documented waterfall trek. Treat connected cascades as one route rather than separate quota entries; access and permits remain unconfirmed.','https://www.youtube.com/watch?v=Kv7gExVVdSs'),
('Torres Falls trail','Hiking & Trekking','Baganihan, Marilog District, Davao City','Waterfall trek documented in a 2017 visit; current permission and route condition need confirmation.','https://traversephilippines.blogspot.com/2017/06/'),
('Cascading Waterfalls trail','Hiking & Trekking','Baganihan, Marilog District, Davao City','Waterfall trek described in a 2017 visit; identity/alias and current access require verification.','https://traversephilippines.blogspot.com/2017/06/'),
('Yellow Hauz','Food Tourism','Davao City; exact current branch address Not confirmed','Included in the 2026 city food crawl for its locally sourced coffee.','https://pia.gov.ph/features/exploring-davao-citys-homegrown-food-scene/'),
("Cecil's Snack Inn & Bakeshop",'Food Tourism','Downtown Davao City; exact branch Not confirmed','City food-crawl stop associated with local snacks and family recipes.','https://pia.gov.ph/features/exploring-davao-citys-homegrown-food-scene/'),
("D' Bread Maker",'Food Tourism','San Pedro Street, Davao City','Long-running bakery included in the 2026 city food crawl.','https://pia.gov.ph/features/exploring-davao-citys-homegrown-food-scene/'),
('Jaltan Food Centrum','Food Tourism','Davao City; exact current branch Not confirmed','City food-crawl stop for Filipino rice cakes and local snacks.','https://pia.gov.ph/features/exploring-davao-citys-homegrown-food-scene/'),
("Yong's Satti",'Food Tourism','Jacinto Street, Davao City','Tausug food stop named in the 2026 city food crawl. Restaurant dietary certification remains unconfirmed.','https://pia.gov.ph/features/exploring-davao-citys-homegrown-food-scene/'),
('Del Mar Painitan','Food Tourism','Bankerohan Public Market, Davao City','Market food stop reported for puto maya and cacao drinks. Keep attached to its exact stall, not a duplicate of the whole market.','https://www.sunstar.com.ph/davao/homegrown-dabawenyo-delicacies-get-featured-in-new-tourism-circuits'),
('Taglucop Estate Vineyard & Winery','Food Tourism','Purok 2, Tacunan, Tugbok, Davao City','Vineyard and winery documented in 2026 reporting; distinct from the Taglucop strawberry venue outside Davao City.','https://mindanews.com/homegrown-winery-opens-next-month-in-davao/','7.10972, 125.52705'),
('Paz Eatery','Food Tourism','Davao City; exact address Not confirmed','Homegrown dining stop documented in a 2026 visitor account.','https://www.rjdexplorer.com/where-to-eat-in-davao-city-homegrown-food-spots/'),
("Chuckie's",'Food Tourism','Davao City; exact address Not confirmed','Homegrown food stop in a 2026 visitor account; confirm full business name and address.','https://www.rjdexplorer.com/where-to-eat-in-davao-city-homegrown-food-spots/'),
('Luala Wellness Spa','Relaxation & Wellness','Units 1–2, G/F EPD Land Building, Km 7 Mandug Road, Buhangin, Davao City','Spa with an operator contact page listing massage services; no treatment benefits or health suitability inferred.','https://lualaspadavao.com/contact'),
('Namm Spa','Relaxation & Wellness','dusitD2 Davao, Stella Hizon Reyes Drive, Pampanga, Davao City','Hotel spa with an official Dusit page. Confirm visitor access and booking.','https://www.dusit.com/dusitd2-davao/specialoffers/namm-spa/'),
('Tomoko Wellness Spa','Relaxation & Wellness','Acacia Hotel Davao, J.P. Laurel Avenue, Lanang, Davao City','Hotel operator names this spa and beauty studio. Confirm current services with the hotel.','https://acaciahotelsdavao.com/ac-facilities/fitness-center/'),
('Yasumi Head Spa — Matina','Relaxation & Wellness','2F PGI Building, GSIS Matina, Davao City','Head-spa branch listed on operator site; branch imagery needs review.','https://yasumiheadspa.ph/branches'),
('Yasumi Head Spa — Buhangin','Relaxation & Wellness','2F DSTI Building, Lapanday Road corner Watusi Street, Buhangin, Davao City','Head-spa branch listed on operator site; exact entrance needs verification.','https://yasumiheadspa.ph/branches'),
('Yasumi Head Spa — V. Mapa','Relaxation & Wellness','2F Unit 9 Coral Quays Building, Panganiban corner V. Mapa Street, Davao City','Davao City head-spa branch; the Tagum branch is outside this request.','https://yasumiheadspa.ph/branches'),
('Thai Royale Spa — Doña Vicenta','Relaxation & Wellness','2F B4L15 Jacinto Extension, Doña Vicenta Village, Davao City','Branch address appears in operator posts.','https://www.salons10.org/PH/Davao-City/528487950355938/Thai-Royale-Spa-Do%C3%B1a-Vicenta-Davao-City'),
('Thai Royale Spa — Ecoland','Relaxation & Wellness','Door 1 Peter Carriedo Building, Tulip Drive, Ecoland, Davao City','Use the address in operator posts; another website shows a conflicting placeholder-like street address.','https://www.salons10.org/PH/Davao-City/528487950355938/Thai-Royale-Spa-Do%C3%B1a-Vicenta-Davao-City'),
('Thai Royale Spa — Matina','Relaxation & Wellness','2F 8Espacio Building, Juna Avenue, Matina, Davao City','Distinct Matina branch with published operator posts.','https://www.salons10.org/PH/Davao-City/803264296194399/Thai-Royale-Spa-Davao-City---Matina-Branch'),
('Thai Boran Premiere — Abreeza','Relaxation & Wellness','3F Abreeza Mall, J.P. Laurel Avenue, Davao City','Spa branch with recent dated operator posts.','https://www.salons10.com/PH/Davao-City/1007577069341221/Thai-Boran-Premiere'),
('Basic Kneads Massage and Wellness Spa','Relaxation & Wellness','2F Gempesaw Building, Quimpo Boulevard corner 3rd Street, Ecoland, Davao City','Massage venue with dated operator posts and a mapped branch listing.','https://www.salons10.com/PH/Davao-City/456731667731990/Basic-Kneads-Massage-and-Wellness-Spa'),
('GMall of Davao','Shopping & Souvenirs','J.P. Laurel Avenue, Bajada, Davao City','Shopping mall listed by its operator.','https://gaisanomalls.com/branches/'),
('GMall of Toril','Shopping & Souvenirs','National Highway corner Lim Street, Toril, Davao City','Toril shopping mall listed by its operator.','https://gaisanomalls.com/branches/'),
('Gaisano Center Azuela Cove','Shopping & Souvenirs','R. Castillo Street corner J.P. Laurel Avenue, Lanang, Davao City','Retail centre within Azuela Cove; record as a distinct shop only if this granularity is wanted.','https://gaisanomalls.com/branches/'),
('Gaisano Market Quirino','Shopping & Souvenirs','Quirino Avenue corner Mabini Street, Davao City','Local grocery/retail stop; souvenir-specific merchandise not confirmed.','https://gaisanomalls.com/branches/'),
('NCCC Mall Buhangin','Shopping & Souvenirs','Km 7 Tigatto Road, Buhangin, Davao City','Shopping mall listed on operator site.','https://nccc.com.ph/business-unit/nccc-malls/'),
('NCCC Panacan','Shopping & Souvenirs','Km 13 National Highway, Panacan, Davao City','Retail centre listed by its operator; tourist relevance should be reviewed.','https://nccc.com.ph/business-unit/nccc-malls/'),
('NCCC Centerpoint','Shopping & Souvenirs','Matina Pangi, Davao City','Retail centre listed by its operator; souvenir range not confirmed.','https://nccc.com.ph/business-unit/nccc-malls/'),
]
for v in manual:add(*v)
# Official directory records remain leads, never certified current operations.
raw=json.loads((OUT/'city-directory-candidates.json').read_text())
alias={
'edennatureparkandresort':'Eden Nature Park','riverfrontbutterflyhouse':'Davao Butterfly House','fardecoagriculturalmultipurposecooperative':'FARDECO Agricultural Cooperative','torilkubobeachside':'Toril Kubo Beach','waterworldbeachresortdavaodarcondevelopmentcorp':'Waterworld Beach Resort Davao','jacksridgeresortandrestaurantcorp':'Jack\'s Ridge Resort and Restaurant','gutierrezdevelopmentcompanyinclaherencia':'La Herencia Art Resource Center','dav aocwndevelopmentcorporationrogeninn'.replace(' ',''):'Rogen Inn','theblo omcoffeeandstartupspacecorporation'.replace(' ',''):'The Bloom Coffee & Start-Up Space','cupsawicoffeeshop':'Cup Sawi','greencoffeeclub':'Green Coffee - Marfori','greencoffeeroasterscorporation':'Green Coffee - Marfori','l achisdessertbakeryinc'.replace(' ',''):'Lachi\'s - Poblacion Market Central','coff ee52'.replace(' ',''):'Cafe 52 - Torres','linmarrapartelle':'Linmarr Apartelles','victoriaplaza':'NCCC Mall VP',
}
for x in raw:
 if 'error'in x:continue
 n=x['name'].replace('\ufffd',"'");k=normal(n);name=alias.get(k,n);cat=x['category'];loc=x['location'];status='New research lead; current operation and photo not confirmed'
 if 'swimming-pools' in x['source'] or any(t in name.lower() for t in ['clubhouse','recreation center']):cat='Relaxation & Wellness'
 if k=='cafesancha':cat='Food Tourism'
 if any(t in k for t in ['crocodile','butterfly']):cat='Wildlife'
 if 'laherencia'in k:cat='Cultural Heritage'
 if cat=='Food Tourism'and not any(t in k for t in ['cafe','coffee','bakeshop','bakery','annipie','kapew','kape','platitos','mr']) :status='Hold: public food venue identity needs confirmation'
 if any(t in k for t in ['airport','internationalairport'])or 'airport'in loc.lower():status='Hold: airport access and exact public venue need confirmation'
 if any(t in k for t in ['homeowners','timezone','eventcenter','outdooradventureservices']):status='Hold: private access or category fit not established'
 if k=='victoriaplaza':status='Excluded: Victoria Plaza/NCCC Mall VP closed December 2025'
 if k in ['vikkismoney7changingservices','singaporeiiimoneychanger']:status='Hold: money changer; souvenir tourism use not established'
 add(name,cat,loc,'City directory lists this '+('shopping venue.'if cat=='Shopping & Souvenirs'else 'establishment. Current tourist access and services require confirmation.'),x['source'],x['coordinates'],status,'Davao City tourism directory', 'Directory can contain old addresses. Confirm relocation, current access, exact entrance and a real venue photo. Missing rates and duration remain unconfirmed.')
# NCCA identity records are useful for heritage research, not evidence of permission to enter.
ncca_url='https://talapamana.ncca.gov.ph/index.php/component/content/article/talapamana-mindanao?Itemid=101&catid=11'
ncca=json.loads((OUT/'ncca-davao-city-raw.json').read_text())
parents={0:'Magsaysay Park',1:'Davao Chinatown',2:'Davao Chinatown',3:'Davao Chinatown',4:'Davao Chinatown',16:"Osmeña Park",17:'Mintal Japanese Cemetery',23:'Davao City Hall',26:'Monument of Eternal Peace',27:'Sta. Ana Wharf',38:'San Pedro Cathedral',39:'Kabilin Mindanao Folk Arts Museum & Studies Center',40:'Japanese Tunnel',43:'Osmeña Park',44:'Rizal Park Davao City',45:"People's Park",52:'Toril Public Park',59:'Datu Bago Gallery',62:'Museo Dabawenyo',64:'Waterfront Insular Hotel Davao',68:'Osmeña Park',69:'Roxas Night Market',75:'Mintal Japanese Cemetery',78:'Tola - Kan-anan sa Balay Oboza'}
for i,r in enumerate(ncca):
 n=r[2].replace('Osme\ufffda','Osmeña');cat='Cultural Heritage';status='New heritage research lead; public access and current condition not confirmed';loc='Davao City; exact location Not confirmed'
 if i==25:cat='Beach & Island';loc='Talomo, Davao City'
 if i==76:cat='Nature & Adventure'
 if i==74:cat='Food Tourism'
 if i==56:n='Dacudao Ancestral Home / Locsin Dance Studio'
 if i==57:continue
 if i in parents:status='Existing parent/related venue; no separate duplicate destination'
 if any(t in n.lower()for t in ['hospital','school','college','camp captain','university','fire station','bangko sentral','social security','national bank','assurance company','manila bulletin']):status='Hold: institutional property; tourist entry not established'
 if any(t in n.lower()for t in ['house','residence','mansion','home','compound']):status='Hold: private heritage property; visitor permission not established'
 add(n,cat,loc,'Named tangible cultural property in NCCA inventory; registration does not establish current tourist access.',ncca_url,status=status,source_type='NCCA heritage inventory')
 if i in parents:rows[-1]['existing_match']='Parent/related record: '+parents[i];rows[-1]['review_status']='Existing parent/related venue; no separate duplicate destination'
 if i==21:
  rows[-1].update(location='Mintal Elementary School, Mintal, Davao City',coordinates='7.09396, 125.50020',coordinate_status='OSM reference; exact school entrance and visitor permission not confirmed',source=ncca_url+' | https://philhistoricsites.nhcp.gov.ph/labels/davao-city/ | https://mapcarta.com/N12076639250')
# Spa profiles: directory data alone, no stock photos or inferred therapeutic benefits imported.
spas=json.loads((OUT/'spa-directory-candidates.json').read_text())
for x in spas:
 if 'error'in x:continue
 n=x['name'].replace('\ufffd','—');status='New wellness directory lead; exact branch and current services not confirmed'
 if any(t in n.lower()for t in ['home service','home services','mobile massage','home & hotel']):status='Excluded: mobile/home service, not a visitable destination'
 if 'marco polo'in n.lower():status='Hold: hotel operating status and spa existence require confirmation'
 if 'namm spa' in n.lower():n='Namm Spa'
 if 'solaz' in n.lower()and 'ecoland'in n.lower():n='Solaz Massage & Spa Ecoland'
 if 'elysia'in n.lower():n='Elysia Wellness Spa'
 add(n,'Relaxation & Wellness','Davao City; branch address Not confirmed','Massage/spa directory record; verify address and normal tourist services with the operator. Directory stock photos are not accepted as real venue photos.',x['source'],status=status,source_type='Third-party spa directory')
# Manual safety/access exclusions: do not promote restricted conservation facilities as open attractions.
for r in rows:
 if r['name']=='National Bird Breeding Sanctuary':r['review_status']='Hold: conservation breeding facility; public tourist access not established'
 if r['name']=='Barangay Eden birding trail':r['review_status']='Hold: historic birding route; current permission and exact trail not established'
 if r['name']=='Catigan Mountain Breeze Resort':r['review_status']='Hold: possible alias of existing Catigan Mountain Resort'
# Final category/alias review. Pool/inn directory entries are not nature attractions merely because they have a pool.
for r in rows:
 k=normal(r['name'])
 if k=='cafe52':r['existing_match']='restaurants: Cafe 52 - Torres';r['review_status']='Existing identity or alias; do not add again'
 if k in ['cafejulieta','jadebythesearestobar','villanildarestaurant']:r['category']='Food Tourism';r['basic_information']='City-listed dining venue; review its food-tourism relevance and current visitor services.'
 if k in ['mamayinnandresortsinc','linmarrapartelles','schatztravellershaus']:r['category']='Relaxation & Wellness';r['review_status']='Hold: accommodation/pool venue; separate day-visitor access not established'
 if k in ['peace monument'.replace(' ',''),'japanesebunker']:r['review_status']='Hold: exact site/possible alias needs verification'
 if k in ['dav aointernationalairportterminalbuilding'.replace(' ',''),'umgymnasiummultitest']:r['review_status']='Hold: institutional/security access; not a confirmed visitor attraction'
 if k.startswith('andresbonifaciomonumenttoril') or k=='durianmonumenttoril':r['review_status']='Existing parent/related venue; no separate duplicate destination';r['existing_match']='Parent/related record: Toril Public Park'
 if k=='suloclocktower':r['review_status']='Hold: review together with Sangguniang Panglungsod heritage complex, not a separate quota entry'
 if k=='furukawaplantationnationaldevelopmentcompany':r['review_status']='Hold: review together with Furukawa Administration Building; do not duplicate the same complex'
 if k=='barangaymintaljapaneseheritagesite':r['review_status']='Existing parent/related venue; no separate duplicate destination';r['existing_match']='Umbrella heritage area containing already catalogued Mintal sites'
 if k.startswith('thespaatsedaabreeza'):r['review_status']='Hold: spa service not confirmed by hotel operator'

# Collapse repeated identities across sources; retain specific branch names when clearly supplied.
def key(n):
 k=normal(n).replace('davaocity','').replace('davao','')
 if 'yasumiheadspa'in k:return 'yasumiheadspa'+('buhangin'if'buhangin'in k else 'matina'if'matina'in k else 'vmapa'if'vmapa'in k else '')
 if 'thairoyalespa'in k:return 'thairoyalespa'+('matina'if'matina'in k else 'ecoland'if'ecoland'in k else 'donavicenta'if'donavicenta'in k else '')
 return k
unique={};dup=[]
for r in rows:
 k=key(r['name'])
 if k in unique:
  a=unique[k];a['source']+=' | '+r['source'];
  if r['existing_match']:a['existing_match']=r['existing_match'];a['review_status']='Existing identity or alias; do not add again'
  dup.append(r);continue
 unique[k]=r
rows=list(unique.values())
for r in rows:
 if r['category']=='Wildlife'and 'Existing'not in r['review_status']:r['import_ready']='No — access not established'
fields=list(rows[0])
for file,items in [('all-reviewed-records.csv',rows),('new-research-leads.csv',[r for r in rows if r['review_status'].startswith('New')]),('held-or-existing.csv',[r for r in rows if not r['review_status'].startswith('New')])]:
 with (OUT/file).open('w',encoding='utf-8-sig',newline='')as f:w=csv.DictWriter(f,fieldnames=fields);w.writeheader();w.writerows(items)
(OUT/'all-reviewed-records.json').write_text(json.dumps(rows,indent=2),encoding='utf-8')
summary=[]
for cat in CATS:
 a=[r for r in rows if r['category']==cat];new=[r for r in a if r['review_status'].startswith('New')];summary.append(dict(category=cat,target=50,new_research_leads=len(new),existing_or_parent=sum('Existing'in r['review_status']for r in a),held_or_excluded=sum(not r['review_status'].startswith('New')and 'Existing'not in r['review_status']for r in a),shortfall=max(0,50-len(new))))
report=dict(checked_on='2026-12-12',scope='Davao City only',requested=400,distinct_reviewed=len(rows),new_research_leads=sum(r['review_status'].startswith('New')for r in rows),import_ready=0,catalogue_modified=False,categories=summary)
(OUT/'summary.json').write_text(json.dumps(report,indent=2),encoding='utf-8')
md=['# Davao City destination research — 12 December 2026','', '**This is a research list, not 400 verified or import-ready destinations.** All eight planner interests were researched. Existing identities, parent features, private properties and unsuitable candidates are separated. No application records or planner code were changed.','', '| Interest | Target | New research leads | Existing / parent | Held / excluded | Lead shortfall |','|---|---:|---:|---:|---:|---:|']
for x in summary:md.append('| '+x['category']+' | 50 | '+str(x['new_research_leads'])+' | '+str(x['existing_or_parent'])+' | '+str(x['held_or_excluded'])+' | '+str(x['shortfall'])+' |')
md+=['','A research lead means a named place has a source and was not matched to the catalogue; it does **not** mean its present operation, public access, exact entrance, hours or photo has been confirmed. Heritage registration is not tourist-access permission. A shop may be a separate business inside an existing mall, while park sculptures and markers are not counted as new attractions when their parent is already listed.','', '## Files','', '- new-research-leads.csv: source-linked leads with location/basic information and all unknown fields marked Not confirmed.','- held-or-existing.csv: duplicates, parent features, institutional/private locations and status conflicts.','- all-reviewed-records.csv / .json: complete review.','', '## Important findings','', '- Wildlife: no new public-access-ready attraction established. The Eden breeding sanctuary and historical Eden birding route are held for access verification. Existing eagle, crocodile, butterfly and conservation-park listings are not new additions.','- Beach: no Samal, Talikud, Mati or other outside-city beaches used to fill the quota. Shoreline names are not automatically safe or open swimming spots. [City swimming restriction](https://davaocity.gov.ph/disaster-risk-reduction-mitigation/swimming-in-beaches-near-coastal-road-banned/).','- Hiking: Tagurano/Talomo restricted trails are not promoted as open without a verified reopening. [City notice](https://davaocity.gov.ph/local-government/city-govt-to-public-abide-by-the-environmental-protocols-regulations/).','- Shopping: the city tourism directory includes old Aldevinco addresses. Confirm relocation with each shop. Victoria Plaza/NCCC Mall VP is excluded following [2026 closure coverage](https://mindanews.com/a-sendoff-for-victoria-plaza-the-plaza-for-all/).','- Food: city-listed cafes are leads, not proof of a special culinary tour or dietary suitability. Halal certification and allergy support are not inferred.','- Wellness: no medical benefit or safety claim inferred. Directory coordinates and stock photos are not treated as verified branch details.','', '## New research leads by interest','']
for cat in CATS:
 md+=['### '+cat,'','| Place | Published location / area | Basic information | Source |','|---|---|---|---|']
 for r in rows:
  if r['category']!=cat or not r['review_status'].startswith('New'):continue
  md.append('| '+r['name'].replace('|','/')+' | '+r['location'].replace('|','/')+' | '+r['basic_information'].replace('|','/')+' | [Source]('+r['source'].split(' | ')[0]+') |')
 md.append('')
(OUT/'review.md').write_text('\n'.join(md),encoding='utf-8');print(json.dumps(report,ensure_ascii=True,indent=2))

leads=[r for r in rows if r['review_status'].startswith('New')]
selected=[]
for cat in CATS:selected.extend([r for r in leads if r['category']==cat][:50])
with (OUT/'up-to-50-per-interest.csv').open('w',encoding='utf-8-sig',newline='')as f:
 w=csv.DictWriter(f,fieldnames=fields);w.writeheader();w.writerows(selected)
assert len({key(r['name'])for r in rows})==len(rows)
assert all(r['source'].startswith('http')for r in rows)
assert all(r['opening_hours']=='Not confirmed'and r['visit_duration']=='Not confirmed'and r['dot_accreditation']=='Not confirmed'for r in rows)
print(json.dumps({'selected_up_to_50_per_interest':len(selected),'unique_names_checked':True,'source_links_present':True,'unknown_fields_preserved':True,'database_read_only':True}))
