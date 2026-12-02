import hashlib
import math
import uuid

from qdrant_client import models as m


def eq(key, value):
    return m.FieldCondition(key=key, match=m.MatchValue(value=value))


class Index:
    def __init__(self, client, collection="courserag_e5_v1", dimension=768):
        self.client, self.collection, self.dimension = client, collection, dimension

    def initialize(self):
        if not self.client.collection_exists(self.collection):
            self.client.create_collection(self.collection,
                vectors_config={"dense": m.VectorParams(size=self.dimension, distance=m.Distance.COSINE)},
                sparse_vectors_config={"bm25": m.SparseVectorParams(modifier=m.Modifier.IDF)})
            for name, kind in [("instance", m.PayloadSchemaType.KEYWORD), ("course_id", m.PayloadSchemaType.INTEGER),
                               ("source_id", m.PayloadSchemaType.INTEGER), ("revision", m.PayloadSchemaType.INTEGER)]:
                self.client.create_payload_index(self.collection, name, kind, wait=True)

    def replace(self, data, passages):
        points = []
        for position, passage in enumerate(passages):
            identity = f'{data["instance"]}:{data["source_id"]}:{data["revision"]}:{position}'
            payload = {k: data[k] for k in ("instance", "course_id", "source_id", "revision", "content_hash", "title", "section")}
            payload.update(text=passage["text"], location=passage.get("location", ""), position=position,
                           text_hash=hashlib.sha256(passage["text"].encode()).hexdigest())
            points.append(m.PointStruct(id=str(uuid.uuid5(uuid.NAMESPACE_URL, identity)),
                vector={"dense": passage["dense"], "bm25": m.SparseVector(**passage["sparse"])}, payload=payload))
        for start in range(0, len(points), 32):
            self.client.upsert(self.collection, points[start:start + 32], wait=True)
        self.client.delete(self.collection, m.FilterSelector(filter=m.Filter(
            must=[eq("instance", data["instance"]), eq("source_id", data["source_id"])],
            must_not=[eq("revision", data["revision"])])), wait=True)

    def delete(self, data):
        self.client.delete(self.collection, m.FilterSelector(filter=m.Filter(
            must=[eq("instance", data["instance"]), eq("source_id", data["source_id"])])), wait=True)

    def search(self, request, permitted, embedding, min_dense=0.78):
        if not permitted:
            return []
        filters = m.Filter(must=[eq("instance", request.instance), eq("course_id", request.course_id)],
            should=[m.Filter(must=[eq("source_id", r.source_id), eq("revision", r.revision),
                                   eq("content_hash", r.content_hash)]) for r in permitted])
        dense = self.client.query_points(self.collection, query=embedding["dense"], using="dense",
                                        query_filter=filters, limit=20).points
        lexical = self.client.query_points(self.collection, query=m.SparseVector(**embedding["sparse"]),
                                          using="bm25", query_filter=filters, limit=20,
                                          with_vectors=["dense"]).points
        # RRF determines ranking, never confidence. Check raw semantic agreement also for
        # lexical candidates outside the dense top 20, rather than silently discarding them.
        dscores = {p.id: p.score for p in dense}
        for point in lexical:
            if point.id not in dscores:
                vector = (point.vector or {}).get("dense", [])
                query = embedding["dense"]
                denominator = math.sqrt(sum(v*v for v in vector) * sum(v*v for v in query))
                dscores[point.id] = sum(a*b for a, b in zip(vector, query)) / denominator if denominator else 0
        lscores = {p.id: p.score for p in lexical}
        ranking, records = {}, {}
        for branch in (dense, lexical):
            for rank, point in enumerate(branch, 1):
                records[point.id] = point.payload
                ranking[point.id] = ranking.get(point.id, 0) + 1 / (60 + rank)
        output, seen = [], set()
        for key in sorted(ranking, key=ranking.get, reverse=True):
            if dscores.get(key, 0) < min_dense:
                continue
            payload = records[key]
            if payload["text_hash"] in seen:
                continue
            seen.add(payload["text_hash"])
            output.append({**payload, "score": ranking[key], "dense_score": dscores.get(key, 0),
                           "lexical_score": lscores.get(key, 0)})
            if len(output) >= request.limit:
                break
        return output
