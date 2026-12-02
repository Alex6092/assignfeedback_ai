"""Optional offline checks against the pinned model assets (no download during pytest)."""
from pathlib import Path

import pytest

ASSETS = Path(__file__).resolve().parents[1] / '.validation'


@pytest.mark.skipif(not (ASSETS / 'e5/tokenizer.json').exists(), reason='Pinned tokenizer not downloaded')
def test_real_e5_token_budget_for_french_tables_and_code():
    from transformers import AutoTokenizer
    from courserag.extract import chunks, html_blocks
    tokenizer = AutoTokenizer.from_pretrained(ASSETS / 'e5', local_files_only=True)
    text = html_blocks('<h2>Références et pointeurs</h2><pre>' + '    std::cout &lt;&lt; "Élève";\n' * 300 + '</pre>'
                       '<table><tr><th>Commande</th><th>Rôle</th></tr>'
                       + '<tr><td>connectToHost()</td><td>Connexion réseau</td></tr>' * 150 + '</table>')
    result = list(chunks(text, tokenizer, title='La mémoire : références et pointeurs'))
    assert len(result) > 5
    assert all(len(tokenizer.encode('passage: ' + chunk)) <= 512 for chunk in result)
    assert any('\n    std::cout' in chunk for chunk in result)
    assert any('connectToHost()' in chunk and 'Commande' in chunk for chunk in result)


@pytest.mark.skipif(not (ASSETS / 'bm25/french.txt').exists(), reason='Pinned BM25 not downloaded')
def test_real_bm25_french_and_technical_terms():
    from fastembed import SparseTextEmbedding
    model = SparseTextEmbedding('Qdrant/bm25', language='french', specific_model_path=str(ASSETS / 'bm25'),
                                local_files_only=True)
    passage = next(model.embed(['La connexion réseau utilise QTcpSocket et connectToHost().']))
    query = next(model.query_embed('connectToHost QTcpSocket'))
    assert set(passage.indices) & set(query.indices)
    assert all(passage.values > 0)
