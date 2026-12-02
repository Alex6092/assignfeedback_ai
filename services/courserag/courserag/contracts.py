import base64
from typing import Annotated, Literal

from pydantic import BaseModel, ConfigDict, Field, field_validator


class Contract(BaseModel):
    model_config = ConfigDict(extra="forbid")


class Scope(Contract):
    instance: str = Field(pattern=r"^[a-zA-Z0-9_-]{16,64}$")
    course_id: int = Field(gt=0)


class SourceRef(Contract):
    source_id: int = Field(gt=0)
    revision: int = Field(gt=0)
    content_hash: str = Field(pattern=r"^[a-f0-9]{64}$")


class Ingestion(Scope, SourceRef):
    title: str = Field(max_length=512)
    section: str = Field(default="", max_length=512)
    format: Literal["html", "pdf", "docx", "txt", "md"]
    content: str = Field(max_length=28_000_000)

    @field_validator("content")
    @classmethod
    def valid_base64(cls, value):
        base64.b64decode(value, validate=True)
        return value


class Delete(Scope):
    revision: int = Field(gt=0)


class Search(Scope):
    query: str = Field(min_length=1, max_length=4000)
    allowed: list[SourceRef] = Field(max_length=5000)
    limit: int = Field(default=6, ge=1, le=6)


class Embed(Contract):
    texts: list[Annotated[str, Field(max_length=200_000)]] = Field(min_length=1, max_length=32)
    query: bool = False


class ChunkRequest(Contract):
    text: str = Field(max_length=2_000_000)
    title: str = Field(default="", max_length=512)
