"""Build the reviewable research inventory; never writes application data."""
import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'database/data/listing-photos/davao-42-2026-11-29'
OUT.mkdir(parents=True, exist_ok=True)
# Coordinates are source-published site references, not surveyed entrances.
ROWS = [
('Gran Verde Family Farm','Farm Tourism','Lacson, Calinan, Davao City',7.21235,125.43251,'Davao City'),
('Davao Butterfly House','Wildlife','Riverfront Corporate City, Ma-a, Davao City',7.09579,125.59567,'Davao City'),
('Sonnen Berg Mountain View','Nature & Leisure','Crossing S, Marilog, Davao City',7.36034,125.29059,'Davao City'),
('Mindanao Taoist Temple','Cultural Heritage','RGA Village, Agdao, Davao City',7.09176,125.62062,'Davao City'),
('Altitude Indoor Trampoline Park','Sports & Recreation','Damosa Complex, Lanang, Davao City',7.102,125.63403,'Davao City'),
('Solaz Massage & Spa Ecoland','Wellness & Spa','Ecoland, Davao City',7.04922,125.59079,'Davao City'),
('Secdea Beach Resort','Beach & Leisure','Island Garden City of Samal',None,None,'Island Garden City of Samal'),
('Sea Eagle Beach Resort','Beach & Leisure','Mabini, Davao de Oro',None,None,'Davao de Oro'),
('The Berries Farm Cabin & Restaurant','Farm Tourism','Bansalan, Davao del Sur',None,None,'Davao del Sur'),
('Erry Cactus Farm','Farm Tourism','Bansalan, Davao del Sur',None,None,'Davao del Sur'),
('Babu Santa Beach','Beach & Leisure','Talikud Island, Island Garden City of Samal',None,None,'Island Garden City of Samal'),
('Kanlawig Hot Spring Resort','Nature & Leisure','Maragusan, Davao de Oro',None,None,'Davao de Oro'),
('Garden of Gethsemane Mountain Resort','Nature & Leisure','Marilog, Davao City',7.47544,125.28490,'Davao City'),
('Polian Temple','Cultural Heritage','Quirino Avenue, Davao City',7.07604,125.61187,'Davao City'),
('Mount Malambo','Adventure & Hiking','Datu Salumay, Marilog, Davao City',7.4912,125.2566,'Davao City'),
('Boulder24','Sports & Recreation','La Herencia, F. Torres Street, Davao City',7.08154,125.60864,'Davao City'),
('La Herencia Art Resource Center','Cultural Heritage','F. Torres Street, Davao City',7.081582,125.609324,'Davao City'),
('Ponce Suites Gallery Hotel','Cultural Heritage','Dona Vicenta, Davao City',7.08392,125.6078,'Davao City'),
('Forest Hill Resort','Nature & Leisure','La Vista Monte, Matina Balusong, Davao City',7.07069,125.55850,'Davao City'),
('Azuela Cove','Nature & Leisure','Lanang, Davao City',7.101557,125.647752,'Davao City'),
('Waterworld Beach Resort Davao','Beach & Leisure','Dumoy, Talomo, Davao City',7.0305125,125.5274531,'Davao City'),
('Mintal Japanese Cemetery','Cultural Heritage','Mintal, Davao City',7.10082,125.49814,'Davao City'),
('Partoza Durian Farms','Farm Tourism','Biao Escuela, Tugbok, Davao City',7.16265,125.52689,'Davao City'),
('Davao City Botanical Garden','Nature & Leisure','Marfori Heights, Davao City',7.08106,125.60181,'Davao City'),
('Cinematheque Centre Davao','Cultural Heritage','Palma Gil Street, Davao City',7.06983,125.60926,'Davao City'),
('Hills View Mountain Villa','Nature & Leisure','Bongbong, Datu Salumay, Marilog, Davao City',7.4791,125.29325,'Davao City'),
('Miso Thai Massage Spa','Wellness & Spa','Autoville, F. Torres Street, Davao City',7.08242,125.60991,'Davao City'),
('Rizal Park Davao City','Cultural Heritage','San Pedro Street, Davao City',7.06453,125.60842,'Davao City'),
('Monument of Eternal Peace','Cultural Heritage','Catalunan Grande, Davao City',7.0923,125.5227,'Davao City'),
('Macatabo Farm','Farm Tourism','Sitio Macatabo, Carmen, Baguio District, Davao City',7.12786,125.36244,'Davao City'),
('HoNea Bee Farm','Farm Tourism','Sitio Malinan, Catigan, Toril, Davao City',7.0051086,125.4262781,'Davao City'),
('Magayon Integrated Farm','Farm Tourism','Upper Tamugan, Marilog, Davao City',7.23649038,125.3824198,'Davao City'),
('Huni Farm','Farm Tourism','Wangan, Calinan, Davao City',7.1645375,125.4331406,'Davao City'),
('Wood and Coffee / Gil Bumanlag Gallery','Cultural Heritage','Upper Dampa, Magtuod, Davao City',7.1163829,125.5651052,'Davao City'),
('Kabilin Mindanao Folk Arts Museum & Studies Center','Cultural Heritage','Philippine Women\'s College, Juna, Matina, Davao City',7.05516,125.59407,'Davao City'),
('Gumamela Caverock Farm Resort','Nature & Leisure','Matina Biao, Tugbok, Davao City',7.15029,125.53867,'Davao City'),
('Lantaw Bukid Farm Resort','Nature & Leisure','Los Amigos, Tugbok, Davao City',7.14642,125.47393,'Davao City'),
('Sunridge Farm Resort','Nature & Leisure','Baracatan, Toril, Davao City',7.00198,125.39087,'Davao City'),
('Davao Eagle Ridge Resort','Nature & Leisure','Upper Ulas, Talomo, Davao City',7.05549,125.53902,'Davao City'),
('Sta. Ana Shrine Parish','Cultural Heritage','Sta. Ana Avenue corner Lapu-Lapu Street, Davao City',7.07756,125.61704,'Davao City'),
('Aboitiz Cleanergy Park','Wildlife','Punta Dumalag, Matina Aplaya, Davao City',7.02706,125.57574,'Davao City'),
('ALI Davao Carbon Forest','Wildlife','Bago Gallera, Talomo, Davao City',7.0433,125.5193,'Davao City'),
]
if __name__ == '__main__':
    path = OUT / 'research.json'
    if path.exists():
        raise SystemExit('Inventory already exists; preserve ongoing research.')
    entries = [dict(zip(['name','type','location','latitude','longitude','region'], row),
                    dot_accreditation='not_confirmed',entry_fee_min=None,entry_fee_max=None,
                    visit_duration=None,hours=None,status='pending_photo_and_source_review') for row in ROWS]
    path.write_text(json.dumps(entries,indent=2),encoding='utf-8')
    print(f'Prepared {len(entries)} research entries. Application data unchanged.')
