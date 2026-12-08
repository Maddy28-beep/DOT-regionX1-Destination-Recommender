"""Assemble the checked local catalogue batch. Does not write application data."""
import hashlib, json, re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'database/data/listing-photos/davao-42-2026-11-29'
DESCRIPTIONS = [
 'A family farm in Lacson, Calinan, featuring cacao and farm produce. Contact the farm before arranging an educational visit.',
 'A butterfly attraction within the Riverfront complex in Ma-a. Check current visitor access and butterfly activities with the operator.',
 'A Marilog viewpoint known for mountain scenery and occasional sea-of-clouds views. Visibility depends on the weather.',
 'A Taoist religious site in Agdao with traditional Chinese-style architecture. Respect worship and confirm visitor access before entering.',
 'An indoor trampoline recreation venue in the Damosa area. Ask the operator about current sessions, age rules and safety requirements.',
 'A massage and spa establishment in Ecoland. Contact the branch for current treatments and appointments.',
 'A beach resort in San Isidro, Samal, with published photographs of swimming pools and the coastal grounds. Confirm day-use access and room availability directly.',
 'A coastal resort in Mabini, Davao de Oro. Contact the resort about current day visits, accommodation and sea conditions.',
 'A highland berry farm, cabin and restaurant in Managa, Bansalan. Berry availability and picking activities depend on the season and farm conditions.',
 'A cactus and succulent farm in Bansalan with greenhouse displays. Confirm visitor access and plant-viewing arrangements before travelling.',
 'A beach on Talikud Island known for its white-sand shoreline and coconut trees. Arrange boat transport and confirm access with the local operator.',
 'A hot-spring resort in Maragusan. Confirm current pool access, bathing rules and opening arrangements directly before visiting.',
 'A mountain resort in Marilog with published cabin accommodation. Contact the operator about current access and booking arrangements.',
 'A Chinese temple along Quirino Avenue, also spelled Pulien Temple. Respect religious activities and ask permission before entering or photographing worship areas.',
 'A forested mountain in Datu Salumay, Marilog, documented in botanical research. The map point refers to the mountain, not a verified trailhead; arrange local guidance and access permission.',
 'An indoor bouldering venue at La Herencia on F. Torres Street. Check current climbing sessions, equipment requirements and beginner guidance.',
 'An arts and cultural venue on F. Torres Street with gallery and library spaces. Exhibitions and public access depend on the current programme.',
 'An art-filled hotel in Dona Vicenta featuring works associated with Davao artist Kublai Millan. Ask about access to the gallery areas before visiting.',
 'A resort in La Vista Monte, Matina Balusong, whose operator publishes swimming-pool and leisure facilities. Confirm current day-use arrangements directly.',
 'A waterfront estate in Lanang with coastal open spaces. Public access and available activities vary by area and event; follow on-site rules.',
 'A resort in Dumoy with swimming pools and water slides documented in visitor photographs. Confirm current operating arrangements and pool rules directly.',
 'A historic Japanese cemetery in Mintal associated with Davao\'s pre-war Japanese community. Visit respectfully and confirm access with the caretaker.',
 'A durian farm in Biao Escuela, Tugbok. Farm visits and fruit availability should be arranged directly and depend on the harvest season.',
 'A landscaped city garden in Marfori Heights, also known as Marfori Botanical Garden. Check local access rules before visiting.',
 'An FDCP cinematheque in central Davao that hosts film screenings and cultural programmes. Check the current screening schedule before going.',
 'A highland accommodation and viewpoint in Datu Salumay, Marilog. Mountain views depend on weather; confirm access and reservations with the operator.',
 'A Thai massage establishment in Autoville on F. Torres Street. Contact the branch for current services and appointment availability.',
 'A public plaza beside Davao City Hall and San Pedro Cathedral, centred on the Rizal monument. Be mindful of civic events and worshippers nearby.',
 'A Japanese peace memorial in Catalunan Grande, also called the Monument of Eternal Peace. It is a place of remembrance; confirm access and observe quiet, respectful conduct.',
 'An agricultural learning farm in Carmen, Baguio District, documented by the Agricultural Training Institute. Arrange visits and learning activities with the farm.',
 'A beekeeping farm in Catigan, Toril, offering farm learning visits by arrangement. Contact the farm before travelling and follow its bee-safety guidance.',
 'An integrated farm in Upper Tamugan with documented durian production. Contact the farm for visit permission and seasonal farm activities.',
 'A farm and farm-to-table venue in Wangan, Calinan. Produce, dining and visitor activities depend on the current farm schedule.',
 'A cafe and art space in Magtuod associated with artist Gil Bumanlag. Check current gallery access and cafe hours directly.',
 'A Mindanao folk-arts museum and studies centre within Philippine Women\'s College in Matina. Arrange a visit with the institution and respect campus access rules.',
 'An inland farm resort in Matina Biao, Tugbok, with published pool and cottage photographs. Confirm which facilities are currently available before visiting.',
 'A farm-themed recreation venue in Los Amigos, Tugbok, documented in visitor accounts. Confirm current operations and available facilities directly.',
 'A countryside resort in Baracatan, Toril, with published visitor photographs of its wooded grounds. Contact the operator about current day visits and facilities.',
 'A resort in Upper Ulas whose official site lists an adult swimming pool, rooms and function facilities. Confirm current rates and visitor access directly.',
 'An active Catholic shrine on Sta. Ana Avenue. Religious visits should respect scheduled services and parish photography rules.',
 'A coastal conservation park in Punta Dumalag associated with sea-turtle nesting, mangroves and environmental education. Arrange visits with the operator; wildlife sightings are not guaranteed.',
 'A privately managed forest restoration area in Bago Gallera associated with Ayala Land and the Philippine Eagle Foundation. Public access is not confirmed; arrange permission rather than treating it as an open walk-in attraction.',
]
ALIASES = {
 1:['Riverfront Butterfly House'],2:['Sonnen Berg Mountain View Home'],5:['Solaz Massage and Spa'],
 12:['Garden Gethsemane Mountain Resort','Gethsemane Garden Resort'],13:['Pulien Temple'],
 16:['ARC Library and Gallery','La Herencia Art Resource Centre'],17:['Ponce Suites Art Hotel'],
 20:['Waterworld Davao'],23:['Marfori Botanical Garden','Marfori Heights Botanical Garden'],
 28:['The Eternal Peace','Japanese Peace Memorial Shrine Catalunan Grande'],
 33:['Wood and Coffee','Gil Bumanlag Gallery'],34:['Mindanao Folk Arts Museum and Studies Center','Kabilin Museum'],
 41:['Ayala Land Inc Davao Carbon Forest'],
}
COORDS = {6:(7.17731,125.72608),7:(7.27512,125.84008),8:(6.8911261,125.2654716),
          9:(6.798126,125.233817),10:(6.949323,125.668768),11:(7.33824,126.13512)}
COORD_SOURCES = {
 8:'https://rentechdigital.com/smartscraper/business-report-details/philippines/davao-region/list-of-farmings-in-digos',
 10:'https://commons.wikimedia.org/wiki/File:Samal_beach_1.jpg',
 13:'https://mapcarta.com/W326051527',14:'https://mapcarta.com/N332019043',
 28:'https://mapcarta.com/N7271661310',35:'https://mapcarta.com/W1412215394',
 36:'https://mapcarta.com/W1116535587',37:'https://mapcarta.com/N5306202252',
}
AMENITIES = {4:['adventure_facilities'],5:['spa'],15:['adventure_facilities'],
             18:['pool'],26:['spa'],30:['guided_tours'],33:['restaurant'],38:['pool','overnight_lodging','event_spaces']}

rows = json.loads((OUT/'research.json').read_text(encoding='utf-8'))
assert len(rows)==len(DESCRIPTIONS)==42
manifest=[]
for i,row in enumerate(rows):
 photo_path=OUT/f'{i+1:02d}-photo.json'
 photo=json.loads(photo_path.read_text(encoding='utf-8'))
 assert hashlib.sha256((OUT/photo['file']).read_bytes()).hexdigest()==photo['sha256']
 photo['photo_visually_reviewed']=True
 photo_path.write_text(json.dumps(photo,indent=2),encoding='utf-8')
 if i in COORDS:row['latitude'],row['longitude']=COORDS[i]
 row.update(status='reviewed_for_local_import',description=DESCRIPTIONS[i],aliases=ALIASES.get(i,[]),
            coordinate_precision='Published site reference; entrance not independently verified',
            coordinate_source_url=COORD_SOURCES.get(i),amenities=AMENITIES.get(i,[]),
            itinerary_role='excluded',planning_note='Operational visit details need confirmation before automatic itinerary inclusion.')
 if i==10:row['coordinate_precision']='Photographer camera location; approximate beach reference, not an entrance'
 if i==14:row['coordinate_precision']='Mountain summit reference, not a trailhead'
 if i in [19,21,31,34,40,41]:row['coordinate_precision']='Approximate site or compound reference; confirm entrance locally'
 if i==8:row['location']='Sitio New Bohol, Managa, Bansalan, Davao del Sur'
 if i==6:row['location']='San Isidro, Island Garden City of Samal'
 source_type='other'
 if 'tourism.davaocity.gov.ph' in photo['source_url']:source_type='dot_or_lgu'
 if 'commons.wikimedia.org' in photo['source_url']:source_type='wikimedia_commons'
 if i in [18,34,38,41]:source_type='official_website'
 credit=photo['source_name'][:230]
 if i==0:
  photo.update(source_url='https://cbholganza.com/2026/06/30/gran-verde-farm-from-cobras-to-cacao/',source_name='Charly Holganza - Gran Verde Farm');credit='Charly Holganza / cbholganza.com'
 if i==19:credit='Bobby Timonera / MindaNews'
 if i==31:credit='Gregorio C. Bueno / MindaNews'
 if i==28:credit='Philippines War Memorial Preservation Association; photographed 7 May 2007'
 if i==35:credit='Make It Davao; historical photograph published in 2011'
 if i==36:credit='Scorpio Sojourn; historical photograph published in 2014'
 if i==13:credit='Herbertkikoy / Wikimedia Commons; see source for licence'
 if i==37:credit='Chiloy / Trip.com traveler post'
 entry={**row,**{k:v for k,v in photo.items() if k not in ['index']},'lookup':'name','kind':'Destination',
        'slug':re.sub('[^a-z0-9]+','-',row['name'].lower()).strip('-'),
        'source_type':source_type,'permission_basis':'team_testing_decision',
        'permission_ref':'User 2026-11-29: add all 42 researched destinations locally with one real photo each.',
        'permission_date':'2026-11-29','licence':'Local testing only; public reuse permission not established',
        'credit_text':credit,'show_credit':True,'verification_status':'approved',
        'verified_by':'Codex: exact-place source and photograph review','verified_at':'2026-11-29'}
 manifest.append(entry)
assert len({e['sha256'] for e in manifest})==42
(OUT/'manifest.json').write_text(json.dumps(manifest,indent=2),encoding='utf-8')
(OUT/'research.json').write_text(json.dumps(rows,indent=2),encoding='utf-8')
print('Prepared 42 source-backed local entries and 42 distinct photographs; application database unchanged.')
