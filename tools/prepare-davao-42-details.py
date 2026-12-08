"""Prepare source-backed local data edits; never writes the application database."""
import json, sqlite3
from pathlib import Path

ROOT=Path(__file__).resolve().parents[1]
BATCH=json.loads((ROOT/'database/data/listing-photos/davao-42-2026-11-29/manifest.json').read_text(encoding='utf-8'))
RESEARCH={}
def r(n, sources, note, hours=None, role='excluded', access='unconfirmed', amenities=(), fees=None, website=None):
    RESEARCH[n]=dict(sources=sources, note=note, hours=hours, role=role, access=access,
                     amenities=list(amenities), fees=fees, website=website)

r(1,['https://pia.gov.ph/news/enhanced-tourism-promotions-in-davao-city-bear-fruits/','https://damecacao.com/davao-chocolate/'],
  'Farm visits need advance arrangement. PIA confirms group bookings; a half-hour booking reference is not a verified full-visit duration.',
  hours='By appointment',access='advance_booking',amenities=['guided_tours'])
r(2,['https://waterfront.bitesize.ph/wihd_davao_tourist_spots/','https://wanderlog.com/list/geoCategory/752641/best-views-scenic-lookouts-and-viewpoints-in-davao-city'],
  'Published 8 AM-5 PM listings conflict with a closure report and reports of relocation into Crocodile Park. Confirm this exact standalone attraction before scheduling.',access='conflicting_operating_status')
r(3,['https://www.waze.com/live-map/directions/ph/davao-region/davao-city/sonnen-berg-mountain-view?to=place.ChIJzZTwfzAn-TIRK6d9Z0qsp9g','https://www.klook.com/en-SG/activity/79893-highlands-tour-davao/'],
  'Published map hours distinguish weekdays and weekends. Early cloud views depend on weather; travel time and a multi-stop tour length are not visit duration.',
  hours='Mon-Fri 5:00 AM-5:00 PM; Sat-Sun 4:30 AM-5:00 PM',role='sightseeing',access='public_visits')
r(4,['https://www.trip.com/travel-guide/attraction/davao-city/mindanao-taoist-templeinc-147050575/','https://nosugarcoatings.blogspot.com/2013/12/davao-city-lon-wa-buddhist-temple.html'],
  'No current daily visitor hours confirmed. Do not substitute neighbouring Lon Wa Temple hours; access depends on the temple caretaker.')
r(5,['https://www.findglocal.com/PH/Davao-City/953635651408730/Altitude---Indoor-Trampoline-Park','https://www.glartent.com/PH/Davao-City/953635651408730/Altitude---Indoor-Trampoline-Park'],
  'Current operator-post mirrors publish daily visitor hours. Grip socks and safety rules apply. The one-hour August promotion is expired, so it is not stored as a current universal visit duration or price.',
  hours='10:00 AM-8:00 PM',role='optional',access='public_visits',amenities=['restaurant'])
r(6,['https://www.salons10.org/PH/Davao-City/232179170183624/Solaz-Massage-and-Spa','https://southeastasiatoday.com/philippines/10-best-spas-in-davao-city/','https://tourism.davaocity.gov.ph/explore-the-city/please-see-more/spa-wellness/solaz-massage-and-spa/'],
  'Ecoland branch identity and contact are confirmed by city tourism. Sources disagree on Monday closing time; treatment duration and current prices remain unconfirmed.',access='conflicting_hours')
r(7,['https://www.davaocitydirectory.com/tag/beach-resorts','https://www.traveloka.com/en-en/activities/philippines/product/samal-inland-day-tour-b-2000835178441'],
  'Day visits are published, but a current resort visitor schedule was not confirmed. Booking-office hours and a 10-hour multi-stop tour are not resort hours or time spent at Secdea.',
  amenities=['pool','restaurant'])
r(8,['https://ph.vacations/resorts/sea-eagle-beach-resort-62fcbf1ffda8d77ae76f2d36','https://godavaodeoro.com/tourism/beaches-resorts'],
  'Day-use hours are separate from overnight grounds and room check-in. Cottage and room prices are not entrance fees. Listed base adult entry excludes pool and environmental surcharges.',
  hours='7:30 AM-6:00 PM',role='sightseeing',access='public_visits',amenities=['pool','day_use_cottages','overnight_lodging'],fees=(50,50))
r(9,['https://www.ironwulf.net/2024/01/davao-del-sur-farm-tourism-destinations.html','https://restaurantguru.com/The-Berries-Farm-Cafe-and-Resto-Bansalan'],
  'Published dining hours conflict (7 AM versus 6 AM opening); neither confirms berry-picking hours. Picking is seasonal. No full-visit duration or current farm entrance fee confirmed.',access='conflicting_hours',amenities=['restaurant','overnight_lodging'])
r(10,['https://www.trip.com/travel-guide/attraction/bansalan/erry-cactus-farm-136777810/?curr=USD&locale=en-XX'],
  'Travel listing publishes 6 AM-6 PM for the Bansalan cactus farm. Confirm seasonal changes directly; no full-visit duration or entrance fee was verified.',
  hours='6:00 AM-6:00 PM',role='sightseeing',access='public_visits')
r(11,['https://samalguide.com/resort/babu-santa/','https://www.philippinescompass.com/babu-santa-beach-talikud-samal-day-trip-guide/'],
  'Landing and transport require boat arrangements. Current fees have conflicting reports; map point is a photographer beach reference, not an entrance. Remains outside the road-based automatic planner.',access='boat_arrangement')
r(12,['https://wayph.com/kanlawig-hot-spring-resort/','https://www.waze.com/live-map/directions/ph/davao-region/maragusan-%28san-mariano%29/kanlawig-hot-spring-resort?to=place.ChIJcwsXUwDx-zIR1_EPnTdhq1A'],
  'Hot springs and cottages are documented, but the quoted fees are from 2020. No current opening schedule or visit duration confirmed; historical rates were not imported.',amenities=['hot_springs'])
r(13,['https://www.waze.com/live-map/directions/ph/davao-region/davao-city/garden-of-gethsemane-mountain-resort?to=place.ChIJiTh0GJcr-TIRBtfgxDs6OgI','https://uniquetravelingplaces.blogspot.com/2014/05/garden-of-gethsemane-davao-city.html'],
  'Map listing publishes 8 AM-6 PM, but the visitor account describes caretaker permission at a private retreat. Confirm public day access and reservations before scheduling.',
  hours='8:00 AM-6:00 PM',access='permission_needed')
r(14,['https://davaozencenter.wordpress.com/zen-meditation-for-beginners-in-davao/','https://www.sunstar.com.ph/more-articles/in-the-heart-of-davao-buddhist-traditions'],
  'A published Tuesday meditation seminar is an activity schedule, not general tourist opening hours or a universal visit duration. Confirm temple visitor access; generic directory claims were not adopted.')
r(15,['https://jurcon.ums.edu.my/ojums/index.php/jtbc/article/download/5375/3495'],
  'Research confirms the Datu Salumay mountain, but no verified public trailhead, permit process, opening schedule or guided hiking duration was found. Do not use similarly named Bukidnon mountain details.',access='trail_access_unconfirmed')
r(16,['https://www.climbsea.com/gyms/boulder24-davao','https://www.wheninmanila.com/5-exciting-activities-to-try-in-davao-this-summer/','https://mapcarta.com/N12109391796'],
  'Schedules conflict, especially Tuesday and weekend opening, and age-group sessions differ. Confirm with the gym. Published day-pass and rental prices do not establish full-visit duration.',access='conflicting_hours')
r(17,['https://www.govern1.com/PH/Davao-City/107625198938925/Art-Resource-Center-Library-and-Gallery','https://www.createphilippines.com/public/creative-work/763-la-herencia-davao-art-resource-center-library-and-gallery'],
  'Operator-post mirror publishes library/gallery hours with later opening on Tuesdays and Sundays. Exhibition dates and event admission vary; no general admission fee or visit duration confirmed.',
  hours='Mon,Wed-Sat 9:00 AM-7:00 PM; Tue,Sun 1:00 PM-7:00 PM',role='sightseeing',access='public_visits')
r(18,['https://poncesuitesgallery.wordpress.com/','https://www.phtourguide.com/ponce-suites-gallery-hotel/'],
  'Hotel art collections are documented. Hotel reception, room check-in and cafe opening are not public gallery access hours; ask permission before a non-guest gallery visit.',access='gallery_access_unconfirmed',amenities=['overnight_lodging'])
r(19,['https://www.glartent.com/PH/Davao-City/541312509248983/Forest-Hill-Resort','https://www.santosland.com.ph/resorts/1'],
  'November 2026 operator posts publish weekday/weekend day-tour hours and general admission. Holidays follow the longer schedule according to the operator; confirm holiday exceptions directly. No visit duration published.',
  hours='Mon-Fri 8:00 AM-5:00 PM; Sat-Sun 8:00 AM-7:00 PM',role='sightseeing',access='public_visits',amenities=['sports_courts','restaurant'],fees=(150,150),website='https://www.santosland.com.ph/resorts/1')
r(20,['https://www.trip.com/travel-guide/attraction/davao-city/seaside-promenade-azuela-cove-146574518/','https://evendo.com/locations/philippines/davao/attraction/seaside-promenade-azuela-cove'],
  'Hours apply specifically to the public seaside promenade, not the whole estate or its shops. Tenant and event hours differ. Follow security and walking-lane rules.',
  hours='1:00 PM-6:00 PM',role='sightseeing',access='public_visits',amenities=['walking_trails'])
r(21,['https://www.findglocal.com/PH/Davao-City/383717441795559/Waterworld-Davao'],
  'October 2026 operator post separates pool hours (8 AM-10 PM), beach access (7 AM-4 PM), and overnight admission. The unchanged planner cannot distinguish these facility windows, so automatic inclusion stays off. General adult admission is 190 pesos; concessions differ.',
  hours='Pools 8:00 AM-10:00 PM; beach 7:00 AM-4:00 PM',access='facility_specific_hours',amenities=['pool','day_use_cottages','grilling','restaurant','overnight_lodging'],fees=(190,190))
r(22,['https://tribune.net.ph/amp/story/2025/01/31/ambassador-endo-visits-davao-for-key-projects-and-meetings','https://pia.gov.ph/news/davao-city-to-open-japanese-heritage-tourism-circuit/'],
  'Government and news reports confirm heritage visits, but no current cemetery visiting schedule or duration was verified. Confirm caretaker access; do not use the different Calinan memorial hours.')
r(23,['https://www.findglocal.com/PH/Davao-City/326757557415928/Partoza-Durian-Farms'],
  'No walk-in clients; tours must be arranged at least three days ahead. Published meal-tour packages are not a standalone entrance fee. Opening hours do not imply a confirmed booking.',
  hours='9:00 AM-5:00 PM',access='advance_booking',amenities=['guided_tours'])
r(24,['https://www.mypacer.com/parks/290654/davao-city-botanical-garden-davao-city','https://cpdoapps.davaocity.gov.ph/requirements/download/RSD/CDP%20-%20Extended%20Ecological%20Profile.pdf'],
  'Municipal material confirms the Ruby Street garden identity. Pacer publishes 24/7 access from community map data, not operator certification. Follow local access restrictions; no visit duration or entrance fee confirmed.',
  hours='Open 24 hours',role='sightseeing',access='public_visits',amenities=['walking_trails'])
r(25,['https://fdcp.ph/index.php/cinematheques','https://www.govserv.org/PH/Davao-City/1471853899798964/Cinematheque-Centre-Davao'],
  'Film access follows dated screening programmes. Office hours are not screening windows; free screenings are event-specific. No generic film runtime, visit duration or admission fee imported.',access='event_schedule',website='https://fdcp.ph/index.php/cinematheques')
r(26,['https://www.glotels.com/PH/Davao-City/2032125426902100/HILLS-VIEW-Mountain-VILLA','https://www.windowseat.ph/hills-view-mountain-villa-davao/'],
  'Day visits and overnight stays are advertised. A 2023 report allows entry from 5 AM but does not establish a current full daily schedule; old 70-peso fee not imported. Confirm day-tour times.',amenities=['overnight_lodging'])
r(27,['https://www.manilatouch.com/spa/miso-thai-massage-spa/','https://www.bizippines.com/miso-thai-massage-spa_1r-082-327-0135','https://tourism.davaocity.gov.ph/explore-the-city/please-see-more/spa-wellness/miso-thai-massage-spa/'],
  'F. Torres branch identity confirmed by city tourism; published schedules conflict (10 AM-11 PM versus noon-midnight). No current treatment duration confirmed.',access='conflicting_hours')
r(28,['https://wanderlog.com/place/details/8826059/rizal-park','https://evendo.com/locations/philippines/davao-city/poblacion-district/attraction/rizal-park'],
  'Published listings identify the Davao City Hall/San Pedro public plaza as open 24 hours with free admission. This is not Rizal Park in Manila or Digos. Civic events can restrict areas; no visit duration published.',
  hours='Open 24 hours',role='sightseeing',access='public_visits',fees=(0,0))
r(29,['https://pia.gov.ph/news/davao-city-to-open-japanese-heritage-tourism-circuit/','http://www.pwmemorial.gr.jp/report_373(n).html'],
  'Catalunan Grande memorial identity confirmed. No current public opening hours, entrance fee or visit duration verified. Calinan shrine and Mintal cemetery records must not be substituted.')
r(30,['https://ati2.da.gov.ph/ati-main/content/article/jen-gabao/stethoscope-soil-legacy-macatabo-farm-and-its-gawad-saka-champion','https://www.findglocal.com/PH/Davao-City/1825263264361610/Macatabo-Farm'],
  'Farm learning visits and dining are documented. Buffet/event announcements do not establish daily farm-tour hours; arrange a visit directly. No full-visit duration or standalone entrance fee verified.',access='advance_booking',amenities=['guided_tours','restaurant'])
r(31,['https://honeabeefarm.com/'],
  'Message and arrange an appointment before visiting. Thursday-Saturday hours are published; Wednesday is reservation-only. Closed Monday, Tuesday and Sunday. Do not treat the shop or honey product prices as tour fees.',
  hours='Thu-Sat 9:00 AM-4:00 PM; Wed by reservation; Closed Mon,Tue,Sun',access='advance_booking',amenities=['restaurant','guided_tours'],website='https://honeabeefarm.com/')
r(32,['https://ati2.da.gov.ph/ati-11/content/sites/default/files/2026-03/LUGAS_Newsletter_2024.pdf','https://mindanews.com/photo-of-the-day/2025/10/durian-harvest/'],
  'Sources document production and training material, not regular tourist admission. Confirm visitor permission, hours and tour arrangements with the farm.',access='visitor_access_unconfirmed')
r(33,['https://www.waze.com/live-map/directions/ph/davao-region/davao-city/huni-farm?to=place.ChIJ5z3beiYX-TIRtIs3WV31hrY','https://www.bizippines.com/huni-farm-0936-728-8340','https://restaurantguru.com/Huni-Farm-Davao-City'],
  'Sources agree on Monday closure but disagree on 5 PM versus 6 PM closing. Dining and organic-farm tour availability are distinct; older buffet and tour fees not adopted.',access='conflicting_hours',amenities=['restaurant'])
r(34,['https://justceecee.com/wood-and-coffee-davao/','https://www.davaocitydirectory.com/food-and-beverages/coffee-shops/wood-and-coffee-ph.html','https://coffeeshopdavao.com/'],
  'Current visit account confirms cafe and art space; listed schedules conflict widely. Earlier weekend reservation rules also need confirmation. Cafe hours are not assumed to guarantee gallery access.',access='conflicting_hours')
r(35,['https://yayong.com.ph/contact-us/','https://yayong.com.ph/about-us/'],
  'PWC museum contact: (082) 297-8035 local 171, kabilinmuseum@pwc.edu.ph. Confirm campus and museum access before visiting. Do not import hours of the separate National Museum Kabilin exhibition.',access='campus_access_unconfirmed',website='https://yayong.com.ph/contact-us/')
r(36,['https://www.glotels.com/PH/Davao-City/111893225576093/Gumamela-Caverock-Farm-Resort'],
  'Operator listing publishes 8 AM-6 PM day pass and 200-peso base entrance for ages three and above; pool use costs an additional 250 pesos. Private functions or guided cave activities require confirmation. Day-pass window is not visit duration.',
  hours='8:00 AM-6:00 PM',role='sightseeing',access='public_visits',amenities=['pool','day_use_cottages','restaurant','event_spaces'],fees=(200,200))
r(37,['https://www.glartent.com/PH/Davao-City/909027909258827/Lantaw-Bukid-View-Park-Resort'],
  'July 2026 operator notice reports reopening after flooding and welcomes day tours, picnics and gatherings. Listed daily hours are 9 AM-5 PM; no current entrance fee or visit duration verified.',
  hours='9:00 AM-5:00 PM',role='sightseeing',access='public_visits',amenities=['picnic'])
r(38,['https://mapcarta.com/N5306202252','https://hk.trip.com/moments/detail/toril-2131250-145451343/'],
  'Baracatan identity and contact (0935 086 3943) are published. No current full visitor schedule, admission fee, facility availability or visit duration confirmed.')
r(39,['https://dvoeagleridgeresort.wixsite.com/derr/amenities','https://dvoeagleridgeresort.wixsite.com/derr/contact','https://triptap.com/places/ph/davao-region/davao/davao-eagle-ridge-resort-t04bdf74'],
  'Official operator confirms pools, rooms, meeting facilities, Wi-Fi, billiards and videoke. Directory 8 AM-10 PM business hours do not establish day-use pool access. Confirm day-use admission and schedule first.',access='day_use_access_unconfirmed',amenities=['wifi','games_karaoke'],website='https://dvoeagleridgeresort.wixsite.com/derr')
r(40,['https://www.findglocal.com/PH/Davao-City/368183134206418/Santa-Ana-Shrine-Parish%2C-Davao','https://www.davaocatholicherald.com/mass-schedules/sta-ana-shrine-parish-mass-schedule/'],
  'Parish office and Mass schedules are not general sightseeing hours. Confirm visitor access and avoid disrupting services. No full-visit duration or entrance charge verified.',access='worship_access_unconfirmed')
r(41,['https://www.philstar.com/other-sections/supplements/2026/10/30/2566568/where-pawikans-are-aboitiz-cleanergy-park-pawikan-center-punta-dumalag-davao-city/amp/','https://www.sunstar.com.ph/amp/story/more-articles/cleanergy-park-launched'],
  'Managed conservation visits require appointment. Current educational activities are documented, but historic free entry and 3 PM limits are not current visitor hours. Wildlife encounters and releases are not guaranteed.',
  hours='By appointment',access='advance_booking',amenities=['guided_tours'])
r(42,['https://www.philippineeaglefoundation.org/cf-voluntourist','https://www.ivolunteer.com.ph/time-volunteer/11228'],
  'PEF offers pre-arranged weekend forest-walk and volunteer activities for limited groups. The 7 AM-1 PM event on 21 November 2026 is past and not regular opening hours or visit duration. Bring water and proper clothing.',
  hours='By arrangement; weekend volunteer programmes',access='advance_booking',amenities=['guided_tours','walking_trails'],website='https://www.philippineeaglefoundation.org/cf-voluntourist')

assert set(RESEARCH)==set(range(1,43))
con=sqlite3.connect('file:'+str(ROOT/'database/database.sqlite')+'?mode=ro',uri=True);con.row_factory=sqlite3.Row
records=[]
public_notes={
 2:'Public reports about the separate Butterfly House include a closure report. Confirm the current location and visitor access with Riverfront or Crocodile Park before travelling.',
 8:'Published day-use access is 7:30 AM-6:00 PM. The 50-peso adult base entrance excludes pool and environmental charges; confirm the total before visiting.',
 19:'Published day-tour hours are 8 AM-5 PM on weekdays and 8 AM-7 PM on weekends; ask about holiday arrangements. General admission is listed at 150 pesos, with concessions subject to valid ID.',
 20:'The listed 1 PM-6 PM hours apply to the seaside promenade. Shops, restaurants and events have their own schedules.',
 21:'The operator lists pools from 8 AM-10 PM and beach access from 7 AM-4 PM. General adult admission is listed at 190 pesos; cottages are subject to availability.',
 23:'The farm states that it accepts no walk-in clients. Arrange a tour at least three days before your intended visit.',
 31:'Book or message before visiting. Published farm hours are Thursday-Saturday, 9 AM-4 PM; Wednesday is by reservation, and Monday, Tuesday and Sunday are closed.',
 36:'The listed day pass runs from 8 AM-6 PM. Base entrance is 200 pesos for ages three and above; swimming-pool use costs an additional 250 pesos.',
 42:'The Philippine Eagle Foundation offers forest walks and volunteer activities by advance arrangement on weekends, with limited group capacity. Bring drinking water and wear closed shoes and suitable clothing.',
}
for n,entry in enumerate(BATCH,1):
    research=RESEARCH[n]; current=dict(con.execute('select * from destinations where slug=?',(entry['slug'],)).fetchone())
    assert current['name']==entry['name']
    values={'planning_notes':research['note']}
    if n in public_notes:
        values['description']=entry['description']+' '+public_notes[n]
    if research['hours'] is not None:values['hours']=research['hours']
    if research['website']:values['website_url']=research['website']
    if research['fees'] is not None:values.update(entry_fee_min=research['fees'][0],entry_fee_max=research['fees'][1])
    if research['role']!='excluded':values['itinerary_role']=research['role']
    fields={k:{'expected':current[k],'value':v,'source':research['sources'][0]} for k,v in values.items()}
    records.append({'slug':entry['slug'],'name':entry['name'],'fields':fields,
                    'amenities':[{'key':k,'source':research['sources'][0]} for k in research['amenities']],
                    'review':{'sources':research['sources'],'access':research['access'],'planner_role':research['role'],
                              'hours_status':'published' if research['hours'] else 'not_confirmed',
                              'visit_duration_status':'not_confirmed','fee_status':'published_base_entry' if research['fees'] else 'not_confirmed',
                              'note':research['note']}})
data={'format':'davao-42-details-v1','researched_on':'2026-11-29',
      'scope':'Local evidence-only updates and existing itinerary roles; no planner algorithm changes. No generic visit duration inferred from opening windows, session promotions or multi-stop tours.',
      'records':records}
(ROOT/'database/data/davao-42-details-2026-11-29.json').write_text(json.dumps(data,indent=2),encoding='utf-8')
print(json.dumps({'reviewed':42,'eligible':sum(x['review']['planner_role']!='excluded' for x in records),
                  'published_hours_or_access':sum(x['review']['hours_status']=='published' for x in records)}))
