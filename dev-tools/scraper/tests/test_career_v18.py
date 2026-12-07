import json
from copy import deepcopy
from datetime import datetime, timezone, timedelta
from pathlib import Path
import pytest
import mma_future_scraper.fighter_profiles as fighter_profiles
from mma_future_scraper.fighter_profiles import parse_profile_snapshot
from mma_future_scraper.scoring_evidence import needs_refresh
from mma_future_scraper.import_readiness import build_readiness

FIXTURE = Path(__file__).resolve().parents[3] / 'tests/fixtures/scoring-period/snapshot.json'

def complete_snapshot():
    s=json.loads(FIXTURE.read_text())
    s['body_text']='Synthetic A Pro MMA Record: 2-1-0';s['lines']=['Synthetic A','Pro MMA Record: 2-1-0']
    s['history_exhausted']=True
    s['history_loading_evidence']={'contract_version':1,'canonical_card_dom':True,'cards_count':3,'hidden_cards':0,'controls':[],'first_page_verified':True,'load_complete':True,'navigation_exhausted':True,'pagination_present':False,'filters_present':False}
    for row in s['rows']:
        row.update(data_sport='mma',data_division='pro')
        row['record_labels']=[{'label':'Opponent Record Before Fight','value':'0-0'},{'label':'Fighter Record Before Fight','value':'2-0'}]
    return s

def parse(s):
    p=parse_profile_snapshot(s,s['url']);p['scraped_at']=s['scraped_at'];return p

def test_semantic_labels_ignore_text_order_and_preserve_one_side():
    s=complete_snapshot();p=parse(s);r=p['fight_history'][0]
    assert r['opponent_record_raw']=='0-0' and r['prefight_record_raw']=='2-0'
    assert r['record_evidence']['opponent']['record']['wins']==0
    s['rows'][0]['record_labels']=[{'label':'Fighter Record Before Fight','value':'2-0'}]
    r=parse(s)['fight_history'][0]
    assert r['record_evidence']['fighter']['status']=='known' and r['record_evidence']['opponent']['status']=='unknown'

@pytest.mark.parametrize('field,value',[('hidden_cards',1),('filters_present',True),('pagination_present',True),('load_complete',False),('navigation_exhausted',False),('first_page_verified',False)])
def test_no_complete_career_without_loading_and_scope_proof(field,value):
    s=complete_snapshot();assert parse(s)['career_history_evidence']['complete']
    s['history_loading_evidence'][field]=value
    assert not parse(s)['career_history_evidence']['complete']

def test_completed_pagination_and_inactive_controls_can_prove_full_career():
    s=complete_snapshot();loading=s['history_loading_evidence']
    loading.update(pagination_present=True,all_pages_loaded=True,loaded_pages=3,
                   filters_present=True,filters_active=False)
    evidence=parse(s)['career_history_evidence']
    assert evidence['complete'] and evidence['loading']['loaded_pages']==3

def test_active_narrowing_filter_or_unfinished_pages_block_full_career():
    s=complete_snapshot();loading=s['history_loading_evidence']
    loading.update(pagination_present=True,all_pages_loaded=False)
    assert not parse(s)['career_history_evidence']['complete']
    loading.update(all_pages_loaded=True,filters_present=True,filters_active=True)
    assert not parse(s)['career_history_evidence']['complete']

def test_complete_profile_snapshot_merges_and_deduplicates_pagination(monkeypatch):
    class Response:
        status=200
    class Page:
        url='https://www.tapology.com/fightcenter/fighters/123-test?page=1'
        def evaluate(self, script):
            assert 'control.click' in script
            return {'clicked':False,'rows':2}
        def goto(self,url,**_kwargs):
            self.url=url
            return Response()
    def snapshot(page):
        second='page=2' in page.url
        return {'url':page.url,'rows':[{'data_bout_id':'2'},{'data_bout_id':'3'}] if second else [{'data_bout_id':'1'},{'data_bout_id':'2'}],
                'history_loading_evidence':{'load_complete':True,'hidden_cards':0,'next_page_url':None if second else 'https://www.tapology.com/fightcenter/fighters/123-test?page=2'}}
    monkeypatch.setattr(fighter_profiles,'snapshot_profile_page',snapshot)
    result=fighter_profiles.snapshot_complete_profile_page(Page(),1000)
    assert [row['data_bout_id'] for row in result['rows']]==['1','2','3']
    assert result['history_loading_evidence']['all_pages_loaded'] is True
    assert result['history_loading_evidence']['loaded_pages']==2

def test_text_only_snapshot_cannot_acquire_missing_dom_proof():
    s=complete_snapshot();s.pop('history_loading_evidence')
    for row in s['rows']:row.pop('record_labels')
    p=parse(s)
    assert not p['career_history_evidence']['complete']
    assert all(r['record_evidence']['opponent']['status']=='unknown' for r in p['fight_history'])

def test_neutral_details_do_not_schedule_refetch_but_conflicts_do():
    s=complete_snapshot()
    for row in s['rows']:
        row['record_labels']=[{'label':'Opponent Record Before Fight','value':'N/a'}]
    p=parse(s);now=datetime(2026,10,10,10,tzinfo=timezone.utc)
    for row in p['fight_history']:row['method_category']='unknown'
    assert not needs_refresh(p,now=now)
    report=build_readiness({'profiles':[p]},verification_now=now)
    assert report['source_enrichment']==[] and report['profiles']['neutral_unknown_records']==3
    assert needs_refresh(p,now=now+timedelta(days=7,seconds=1))
    p['fight_history'][0]['record_evidence']['opponent']['status']='conflict'
    assert needs_refresh(p,now=now)

def test_equal_total_different_components_and_missing_identity_block():
    s=complete_snapshot();s['rows'][0]['data_status']='loss'
    assert not parse(s)['career_history_evidence']['complete']
    s=complete_snapshot();s['rows'][0]['links']=[l for l in s['rows'][0]['links'] if '/bouts/' not in l['href']]
    assert not parse(s)['career_history_evidence']['complete']

def test_mixed_scope_requires_each_rows_own_evidence():
    s=complete_snapshot();s['rows'][1].update(data_sport='boxing')
    assert not parse(s)['career_history_evidence']['complete']
    s=complete_snapshot();s['rows'][1].update(data_division='am')
    assert not parse(s)['career_history_evidence']['complete']

def test_postfight_text_is_only_a_candidate_and_conflicting_labels_are_review():
    s=complete_snapshot();row=s['rows'][0];row['record_labels']=[];row['raw_text']+=' Up to 9-1-0 Down to 3-8-0'
    assert parse(s)['fight_history'][0]['record_evidence']['opponent']['status']=='unknown'
    row['record_labels']=[{'label':'Opponent Record Before Fight','value':v} for v in ['1-0','2-0']]
    assert parse(s)['fight_history'][0]['record_evidence']['opponent']['status']=='conflict'

def test_method_stats_are_independent_control():
    s=complete_snapshot();s['record_stats']={'id':'fighterRecordStats','professional_mma':True,'lines':['KO/TKO','1 wins','0 losses','SUB','0 wins','0 losses','DEC','1 wins','1 losses']}
    p=parse(s);assert p['record_summary']['method_statistics']['counts']['ko_tko']['wins']==1
    assert p['fight_history'][0]['method_category']=='decision'

def test_queue_builder_keeps_career_evidence_so_fresh_profiles_are_not_requeued(tmp_path):
    from mma_future_scraper.fighter_profile_queue import _existing_profiles
    s=complete_snapshot();s['body_text']='Synthetic A Pro MMA Record: 2-1-0'
    p=parse(s);now=datetime(2026,10,10,10,tzinfo=timezone.utc)
    assert not needs_refresh(p,now=now)
    path=tmp_path/'fighter_profiles.json';path.write_text(json.dumps({'profiles':[p]}))
    existing=_existing_profiles(path)['by_url'][p['source_url']]
    assert existing['career_history_evidence']==p['career_history_evidence']
    assert not needs_refresh(existing,now=now)


def hidden_kickboxing_snapshot(sport='kickboxing', division=None, **page):
    """A capture as the page loop stored it before hidden non-MMA cards were settled."""
    s=complete_snapshot();extra=deepcopy(s['rows'][0])
    extra.update(hidden=True,data_sport=sport,data_division=division,raw_text='W DEC Kickboxing Kickboxing Decision')
    s['rows'].append(extra)
    pages=[{'url':s['url'],'cards_count':len(s['rows']),'hidden_cards':1,'load_complete':True,'next_page_url':None,**page}]
    s['history_loading_evidence'].update(cards_count=len(s['rows']),hidden_cards=1,load_complete=False,navigation_exhausted=False,
                                         all_pages_loaded=False,loaded_pages=1,load_more_attempts=0,page_evidence=pages)
    s['history_exhausted']=False;s['history_load_complete']=False
    return s

def test_hidden_other_sport_cards_do_not_leave_the_mma_career_unproven():
    p=parse(hidden_kickboxing_snapshot())
    loading=p['career_history_evidence']['loading']
    assert p['career_history_evidence']['complete'] and p['history_exhausted'] and p['period_evidence']['history_exhausted']
    assert loading['hidden_cards']==0 and loading['hidden_cards_all']==1 and loading['hidden_cards_other_sports']==1

@pytest.mark.parametrize('change',[
    lambda s:s['rows'][-1].update(data_sport='mma',data_division='pro'),
    lambda s:s['rows'][-1].update(data_sport=None),
    lambda s:s['history_loading_evidence']['page_evidence'][0].update(hidden_cards=2),
    lambda s:s['history_loading_evidence']['page_evidence'][0].update(load_complete=False),
    lambda s:s['history_loading_evidence']['page_evidence'][0].update(next_page_url='https://www.tapology.com/fightcenter/fighters/1-x?page=2'),
    lambda s:s['history_loading_evidence'].update(load_more_attempts=2),
])
def test_unprovable_hidden_cards_stay_incomplete(change):
    s=hidden_kickboxing_snapshot();change(s)
    assert not parse(s)['career_history_evidence']['complete']

def test_expanded_pages_are_recorded_and_prove_load_more_profiles():
    s=hidden_kickboxing_snapshot(expanded=True);s['history_loading_evidence']['load_more_attempts']=2
    assert parse(s)['career_history_evidence']['complete']
    s['history_loading_evidence']['page_evidence'][0]['expanded']=False
    assert not parse(s)['career_history_evidence']['complete']

def test_stored_profiles_are_reread_offline_by_the_current_parser_revision(tmp_path,monkeypatch):
    from mma_future_scraper import profile_reread
    s=hidden_kickboxing_snapshot()
    monkeypatch.setattr(fighter_profiles,'settle_hidden_other_sport_cards',lambda snapshot:snapshot)
    stored=parse(s);monkeypatch.undo()
    stored.pop('parser_revision');stored.update(fetch_scope='professional_mma_career',last_attempt={'status':'success','at':s['scraped_at']})
    key=stored['source_fighter_id']
    assert not stored['career_history_evidence']['complete']
    profiles=tmp_path/'fighter_profiles.json';profiles.write_text(json.dumps({'profiles':[stored]}))
    snapshots=tmp_path/'runs'/'20261117T000000Z'/'profile_snapshots';snapshots.mkdir(parents=True)
    (snapshots/f'{key}.json').write_text(json.dumps(s))
    report=profile_reread.reread_stored_profiles(profiles,tmp_path/'runs')
    assert report['reread']==1 and report['newly_complete']==1 and report['no_longer_complete']==0 and not report['applied']
    assert json.loads(profiles.read_text())['profiles'][0]==stored
    profile_reread.reread_stored_profiles(profiles,tmp_path/'runs',apply=True)
    reread=json.loads(profiles.read_text())['profiles'][0]
    assert reread['career_history_evidence']['complete'] and reread['parser_revision']==fighter_profiles.PARSER_REVISION
    assert reread['scraped_at']==stored['scraped_at'] and reread['last_attempt']==stored['last_attempt'] and reread['fetch_scope']=='professional_mma_career'
    assert profile_reread.reread_stored_profiles(profiles,tmp_path/'runs')['candidates']==0
    s['scraped_at']='2026-11-18T00:00:00+00:00';(snapshots/f'{key}.json').write_text(json.dumps(s))
    profiles.write_text(json.dumps({'profiles':[stored]}))
    assert profile_reread.reread_stored_profiles(profiles,tmp_path/'runs')['no_snapshot']==1


def record_snapshot(rows, record='2-1-0'):
    """complete_snapshot() with its rows replaced; the labelled record stays Pro MMA."""
    s=complete_snapshot();template=s['rows'][0]
    s['body_text']=f'Synthetic A Pro MMA Record: {record}';s['lines']=['Synthetic A',f'Pro MMA Record: {record}']
    s['rows']=[]
    for i,(status,text) in enumerate(rows):
        row=deepcopy(template);row.update(data_bout_id=str(900+i),data_status=status,raw_text=text)
        for link in row['links']:
            if '/fightcenter/bouts/' in link['href']:link['href']=f'https://www.tapology.com/fightcenter/bouts/{900+i}-x'
        s['rows'].append(row)
    s['history_loading_evidence']['cards_count']=len(rows)
    return s

def test_a_final_result_in_an_event_named_vs_is_not_upcoming():
    p=parse(record_snapshot([('draw','D DEC Jayde Sheeley 3-1 3-2 Draw LFA 223: Francischinelli vs. Piersma 2025 Nov 21'),
                             ('no contest','NC Davi Almeida 4-0 5-0 No Contest SFT 30: Predador vs. Manchinha 2021 Oct 23')]))
    assert not any(row['is_upcoming'] for row in p['fight_history'])
    p=parse(record_snapshot([('upcoming','Jayde Sheeley LFA 250: A vs. B 2027 Jan 21')]))
    assert p['fight_history'][0]['is_upcoming']

def test_modified_rules_mma_is_left_out_of_the_professional_record():
    p=parse(record_snapshot([('win','W Silas Robson Modified Rules MMA Modified MMA Win Games of the Future 2025')]))
    row=p['fight_history'][0]
    assert row['record_eligible'] is False and row['record_eligibility_evidence']=='source_profile_modified_rules_mma'

def test_rows_without_a_division_are_professional_only_when_they_add_up_to_the_labelled_record():
    rows=[('win','W DEC A 1-1 0-0 Decision Event 1 2026 Jun 1'),('win','W SUB B 0-1 0-0 Submission Event 2 2025 Jun 1'),('loss','L DEC C 0-0 0-0 Decision Event 3 2024 Jun 1')]
    s=record_snapshot(rows,'2-1-0')
    for row in s['rows']:row.pop('data_division');row['history_scope']='unknown'
    p=parse(s)
    assert p['history_scope_verified'] and all(r['is_professional'] and r['professional_evidence']=='aggregate_record_match' for r in p['fight_history'])
    s=record_snapshot(rows,'3-1-0')
    for row in s['rows']:row.pop('data_division');row['history_scope']='unknown'
    p=parse(s)
    assert not any(r['is_professional'] for r in p['fight_history'])
