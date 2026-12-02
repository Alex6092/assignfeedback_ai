"""Run inside the API container: real-model smoke test, no Moodle or student data."""
import base64
import concurrent.futures
import hashlib
import json
import os
import time

import httpx


def main():
    url = 'http://127.0.0.1:8000'
    headers = {'Authorization': 'Bearer ' + os.environ['RAG_TOKEN']}
    scope = {'instance': os.environ['RAG_INSTANCE'], 'course_id': 2147483000}
    source = int(time.time() * 1_000_000)
    text = ('Le broker MQTT reçoit les messages publiés par les clients et les distribue aux clients '
            'abonnés aux topics correspondants. Il découple les producteurs des consommateurs. '
            'Un client doit être connecté au broker et abonné au topic pour recevoir les messages.')
    ref = {'source_id': source, 'revision': 1, 'content_hash': hashlib.sha256(text.encode()).hexdigest()}
    def wait_job(client, job_id):
        for _ in range(180):
            response = client.get(url + f'/v1/ingestions/{job_id}')
            response.raise_for_status()
            job = response.json()
            if job['status'] == 'done':
                return
            if job['status'] in ('failed', 'superseded'):
                raise RuntimeError('Job failed: ' + job['error'])
            time.sleep(1)
        raise RuntimeError('Job timeout')
    with httpx.Client(headers=headers, timeout=30) as client:
        client.get(url + '/health/ready').raise_for_status()
        print('READY', flush=True)
        request = {**scope, **ref, 'title': 'Synthetic MQTT smoke test', 'section': 'Test',
                   'format': 'txt', 'content': base64.b64encode(text.encode()).decode()}
        response = client.post(url + '/v1/ingestions', json=request)
        response.raise_for_status()
        try:
            wait_job(client, response.json()['id'])
            print('INDEXED', flush=True)
            search = {**scope, 'query': 'Quel est le rôle du broker MQTT ?', 'allowed': [ref], 'limit': 6}
            found = client.post(url + '/v1/search', json=search)
            found.raise_for_status()
            assert any(h['source_id'] == source for h in found.json()['hits'])
            assert client.post(url + '/v1/search', json={**search, 'allowed': []}).json()['hits'] == []
            assert client.post(url + '/v1/search', json={**search, 'course_id': 2147483001}).json()['hits'] == []
            assert client.post(url + '/v1/search', json=search,
                               headers={'Authorization': 'Bearer invalid'}).status_code == 401
            print('SEARCH_AND_ISOLATION_OK', flush=True)
            def run(_):
                start = time.monotonic()
                response = client.post(url + '/v1/search', json=search)
                response.raise_for_status()
                assert response.json()['hits']
                return time.monotonic() - start
            with concurrent.futures.ThreadPoolExecutor(max_workers=25) as pool:
                durations = sorted(pool.map(run, range(25)))
            print(json.dumps({'synthetic_requests': 25, 'p95_seconds': round(durations[23], 3),
                              'max_seconds': round(durations[-1], 3)}), flush=True)
        finally:
            deleted = client.request('DELETE', url + f'/v1/sources/{source}', json={**scope, 'revision': 2})
            deleted.raise_for_status()
            wait_job(client, deleted.json()['id'])
            print('TEST_SOURCE_REMOVED', flush=True)


if __name__ == '__main__':
    main()
