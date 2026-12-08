"""Build a second evidence pass, preserving the original review and unknowns."""
import json,sqlite3,copy
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
baseline=json.loads((ROOT/'database/data/davao-42-details-2026-11-29.json').read_text(encoding='utf-8'))
records=[copy.deepcopy(r) for r in baseline['records'] if r['review']['planner_role']=='excluded']
updates={
 'wood-and-coffee-gil-bumanlag-gallery':{
  'sources':['https://justceecee.com/wood-and-coffee-davao/','https://kapediaries.com/2021/09/01/coffee-shop-guide-in-davao-city/','https://www.waze.com/live-map/directions/wood-and-coffee-magtuod-biao-rd-davao-city?to=place.w.82313287.822870728.26718332','https://wanderlog.com/place/details/7262532/wood-and-coffee-davao'],
  'hours':'Mon-Fri 9:00 AM-11:00 PM; Sat-Sun 8:00 AM-11:00 PM','role':'sightseeing',
  'duration':'1.5-4 hours (reported typical visit)',
  'note':'October 2026 firsthand report and the updated April 2025 guide agree with current map hours, superseding the 2021 afternoon schedule. Wanderlog publishes a typical 1.5-4 hour visit; this is a reported pattern, not an operator-required duration. Private gallery areas remain off-limits without permission.',
  'public':'Newer published hours are Monday-Friday, 9 AM-11 PM, and Saturday-Sunday, 8 AM-11 PM. A visitor-data listing reports typical visits of 1.5-4 hours; this is not a required stay. Respect private areas.'},
 'huni-farm':{
  'sources':['https://wanderlog.com/place/details/1444723/huni-farm','https://restaurantguru.com/Huni-Farm-Davao-City','https://www.waze.com/live-map/directions/ph/davao-region/davao-city/huni-farm?to=place.ChIJ5z3beiYX-TIRtIs3WV31hrY'],
  'hours':'Tue-Sun 10:00 AM-5:00 PM; Closed Mon','role':'optional',
  'duration':'1.5-3 hours (reported typical visit)',
  'note':'Waze, the restaurant listing updated in November and Wanderlog agree on Tuesday-Sunday 10 AM-5 PM and Monday closure. The isolated 6 PM listing is not adopted. Public walk-in farm/restaurant visits are distinct from reserving a buffet or guided tour. Typical duration is published visitor data, not an operator guarantee.',
  'public':'Published visitor hours are Tuesday-Sunday, 10 AM-5 PM; closed Mondays. Walk-in visits may involve a wait. Reserve buffet tables or guided farm tours separately. A visitor-data listing reports typical visits of 1.5-3 hours.'},
 'miso-thai-massage-spa':{
  'sources':['https://www.findhealthclinics.org/PH/Davao-City/266485213445016/Miso-Thai-Massage-Spa','https://www.bizippines.com/miso-thai-massage-spa_1r-082-327-0135','https://tourism.davaocity.gov.ph/explore-the-city/please-see-more/spa-wellness/miso-thai-massage-spa/'],
  'hours':'12:00 PM-12:00 AM','role':'optional',
  'note':'Operator-post mirror with August 2026 activity lists noon-midnight daily, corroborating the mapped directory for the exact F. Torres branch. This takes precedence over the older 2017 spa guide. Body massage choices are 60, 90 or 120 minutes, with shorter services also listed; no single full-visit duration or current universal fee inferred.',
  'public':'The operator listing publishes daily hours of noon-midnight. Its menu lists body massage options of 60, 90 and 120 minutes; ask which services and appointments are available. Treatment length is separate from total visit time.'},
 'solaz-massage-spa-ecoland':{
  'sources':['https://www.salons10.org/PH/Davao-City/232179170183624/Solaz-Massage-and-Spa','https://tourism.davaocity.gov.ph/explore-the-city/please-see-more/spa-wellness/solaz-massage-and-spa/'],
  'hours':'1:00 PM-10:00 PM','role':'optional',
  'note':'The operator description explicitly states daily 1 PM-10 PM at Ecoland Suites. Use the operator-declared schedule over the third-party Monday-midnight entry. City tourism confirms the branch address and phone. No current full-visit duration or treatment rate verified.',
  'public':'The operator listing states daily hours of 1 PM-10 PM. Confirm an available treatment and appointment with this Ecoland branch before visiting.'},
 'boulder24':{
  'sources':['https://www.climbsea.com/gyms/boulder24-davao','https://cliffculture.com/climbing-gyms/gyms/ph-0014/'],
  'hours':'Mon 2:00 PM-9:00 PM; Tue-Fri 2:00 PM-10:00 PM; Sat-Sun 1:00 PM-8:00 PM','role':'optional','fees':(450,450),
  'note':'Climb SEA public page data marks its gym record last verified 26 November 2026 and supplies the newer schedule, superseding 2024/2025 Tuesday-closed schedules. This is a directory verification, not direct operator confirmation. Standard 16+ own-shoes day pass is 450 pesos; shoes and youth rates differ. Ages 10+; minors need parental waiver. No fixed full-visit duration published.',
  'public':'The updated climbing directory lists Monday 2-9 PM, Tuesday-Friday 2-10 PM and weekends 1-8 PM. Confirm any changes with the gym. Listed entry starts at 450 pesos for ages 16+ with own shoes; rental costs extra. Published access is for ages 10 and above, with a parental waiver required for minors.'},
 'macatabo-farm':{
  'sources':['https://www.findglocal.com/PH/Davao-City/1825263264361610/Macatabo-Farm'],
  'hours':'10:00 AM-5:00 PM','role':'optional','amenities':['overnight_lodging'],
  'note':'Operator-post mirror publishes daily 10 AM-5 PM and advertises a farm restaurant, tiny-cabin stays and farm visits. Buffet seating should be reserved. Pick-and-pay is seasonal and was paused/reopened in August/September; no guaranteed harvest activity, fixed visit duration or admission fee inferred.',
  'public':'The operator listing publishes daily hours of 10 AM-5 PM. Reserve buffet seating and arrange specific activities directly; vegetable picking depends on the harvest. Tiny-cabin stays are advertised separately.'},
 'hills-view-mountain-villa':{
  'sources':['https://www.glotels.com/PH/Davao-City/2032125426902100/HILLS-VIEW-Mountain-VILLA'],
  'fees':(80,80),'amenities':['restaurant','viewing_decks'],
  'note':'Current operator posts explicitly advertise an 80-peso day tour, Skydeck Cafe and Sky Diner. No full current day-visitor schedule or typical visit duration is published. Overnight room access is not opening hours; retain exclusion pending visitor schedule confirmation.',
  'public':'The operator currently advertises an 80-peso day tour, Skydeck Cafe and Sky Diner. Confirm day-visitor opening and closing times before travelling.'},
 'magayon-integrated-farm':{
  'sources':['https://www.glotels.com/PH/Davao-City/111225735112733/Magayon-Integrated-Farm','https://buplant.da.gov.ph/2025/01/30/bpi-032-25-philgap-certificate-magayon-integrated-farm/'],
  'hours':'Farm tours by arrangement','amenities':['guided_tours','overnight_lodging','event_spaces'],
  'note':'May 2026 operator post invites farm tours by booking; October 2026 post confirms overnight and catering services. Posted 8 AM-5 PM schedule omits Saturday and hotel map lists 24-hour operation, so neither becomes a full visitor schedule. PhilGAP certification is agricultural, not DOT accreditation.',
  'public':'The farm advertises tours by advance arrangement, overnight stays and event services. Contact the operator to confirm your visit schedule; accommodation hours are separate from farm-tour access.'},
}
con=sqlite3.connect('file:'+str(ROOT/'database/database.sqlite')+'?mode=ro',uri=True);con.row_factory=sqlite3.Row
for r in records:
 current=dict(con.execute('select * from destinations where slug=?',(r['slug'],)).fetchone())
 r['fields']={};r['amenities']=[];r['review']['followup_on']='2026-11-29';r['review']['result']='No additional reliable general visitor schedule confirmed; previous constraints retained.'
 u=updates.get(r['slug'])
 if not u:continue
 sources=u['sources'];values={'planning_notes':u['note'],'description':current['description']+' '+u['public']}
 for src,dst in [('hours','hours'),('role','itinerary_role'),('duration','visit_duration')]:
  if src in u:values[dst]=u[src]
 if 'fees' in u:values.update(entry_fee_min=u['fees'][0],entry_fee_max=u['fees'][1])
 r['fields']={k:{'expected':current[k],'value':v,'source':sources[0]} for k,v in values.items()}
 if 'duration' in u:r['fields']['visit_duration']['source']='https://wanderlog.com/place/details/'+('1444723/huni-farm' if r['slug']=='huni-farm' else '7262532/wood-and-coffee-davao')
 r['amenities']=[{'key':k,'source':sources[0]} for k in u.get('amenities',[])]
 r['review'].update(sources=sources,note=u['note'],result='Additional sourced details found',planner_role=u.get('role','excluded'))
 if 'role' in u:r['review']['access']='public_visits'
 if 'hours' in u:r['review']['hours_status']='published'
 if 'duration' in u:r['review']['visit_duration_status']='published_reported_typical_not_operator_requirement'
 if 'fees' in u:r['review']['fee_status']='published_base_entry'
out={'format':'davao-31-followup-v1','researched_on':'2026-11-29','scope':'Second pass over 31 excluded destinations. Newer published schedules take precedence with source rationale; unpublished values remain null. Typical visit ranges are attributed reported estimates, not operator limits. No planner logic changes.','records':records}
assert len(records)==31
path=ROOT/'database/data/davao-31-followup-2026-11-29.json'
if path.exists():raise SystemExit('Follow-up already prepared; preserve expected-value guards.')
path.write_text(json.dumps(out,indent=2),encoding='utf-8')
print(json.dumps({'reviewed':31,'with_new_details':len(updates),'newly_eligible':sum(r['review']['planner_role']!='excluded' for r in records)}))
