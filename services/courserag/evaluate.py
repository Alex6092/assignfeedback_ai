"""Run synthetic questions against a current Moodle-authorized snapshot; never change ACLs."""
import argparse
import concurrent.futures
import json
import math
import os
from pathlib import Path
import time
import unicodedata

import httpx


def normalize(text):
    return ''.join(c for c in unicodedata.normalize('NFKD', text.lower()) if not unicodedata.combining(c))


def matches(case, hit):
    source = normalize(hit.get('title', ''))
    evidence = normalize(hit.get('text', ''))
    return normalize(case['source']) in source and all(normalize(t) in evidence for t in case['terms'])


def measure(cases, results, threshold):
    successes = answerable = abstained = negative = errors = 0
    for case, result in zip(cases, results):
        if result.get('error'):
            errors += 1
        hits = [h for h in result.get('hits', []) if h.get('dense_score', 0) >= threshold]
        if case['answerable']:
            answerable += 1
            successes += int(any(matches(case, h) for h in hits))
        else:
            negative += 1
            abstained += int(not hits and not result.get('error'))
    return {'threshold': threshold, 'recall_at_6': successes / max(answerable, 1),
            'abstention_rate': abstained / max(negative, 1), 'errors': errors}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--manifest', required=True, type=Path)
    parser.add_argument('--cases', type=Path, default=Path(__file__).parent / 'evaluation/cpp67.json')
    parser.add_argument('--url', required=True)
    parser.add_argument('--split', choices=['calibration', 'validation'], required=True)
    parser.add_argument('--threshold', type=float, default=0.78)
    parser.add_argument('--concurrency', type=int, default=1)
    parser.add_argument('--repeat', type=int, default=1)
    parser.add_argument('--report', type=Path, required=True)
    args = parser.parse_args()
    if not args.url.startswith('https://') or not 1 <= args.concurrency <= 25 or not 1 <= args.repeat <= 20:
        parser.error('HTTPS, concurrency 1..25 and repeat 1..20 required')
    manifest = json.loads(args.manifest.read_text(encoding='utf-8-sig'))
    cases = [c for c in json.loads(args.cases.read_text(encoding='utf-8')) if c['split'] == args.split] * args.repeat
    if not cases or not manifest['allowed']:
        parser.error('No cases or authorized indexed sources')
    token = os.environ['RAG_TOKEN']
    def run(case):
        start = time.monotonic()
        try:
            response = httpx.post(args.url.rstrip('/') + '/v1/search', headers={'Authorization': 'Bearer ' + token},
                                  json={**manifest, 'query': case['question'], 'limit': 6}, timeout=8)
            response.raise_for_status()
            result = response.json()
        except Exception:
            result = {'error': 'request_failed', 'hits': []}
        return {**result, 'seconds': time.monotonic() - start}
    # Warm model, excluded from timing results.
    run(cases[0])
    with concurrent.futures.ThreadPoolExecutor(max_workers=args.concurrency) as pool:
        results = list(pool.map(run, cases))
    timings = sorted(r['seconds'] for r in results)
    summary = measure(cases, results, args.threshold)
    summary['p95_seconds'] = timings[math.ceil(len(timings) * .95) - 1]
    report = {'split': args.split, 'requests': len(cases), 'concurrency': args.concurrency, 'summary': summary,
              'cases': [{'id': c['id'], 'seconds': r['seconds'], 'error': r.get('error'),
                         'sources': [dict(source_id=h['source_id'], dense_score=h['dense_score']) for h in r['hits']]}
                        for c, r in zip(cases, results)]}
    if args.split == 'calibration':
        report['sweep'] = [measure(cases, results, v / 100) for v in range(65, 96)]
        eligible = [m for m in report['sweep'] if m['recall_at_6'] >= .9 and m['errors'] == 0]
        report['recommended_threshold'] = max(eligible, key=lambda m: (m['abstention_rate'], m['threshold']))['threshold'] if eligible else None
        report['calibration_note'] = 'Run calibration with MIN_DENSE_SCORE=0; freeze the selected threshold before validation.'
    args.report.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding='utf-8')
    print(json.dumps(summary, ensure_ascii=False))
    return 0 if summary['errors'] == 0 and summary['recall_at_6'] >= .9 and summary['p95_seconds'] < 5 else 1


if __name__ == '__main__':
    raise SystemExit(main())
