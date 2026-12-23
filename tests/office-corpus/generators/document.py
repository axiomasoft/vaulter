"""Deterministic OOXML document (.docx) fixture generators for office-corpus."""

from __future__ import annotations

import io
import zipfile
from typing import Dict, List, Tuple

FIXED_ZIP_TIME: Tuple[int, int, int, int, int, int] = (2026, 1, 1, 0, 0, 0)
FIXED_EXTERNAL_ATTR: int = 0o644 << 16


def build_deterministic_zip(entries: List[Tuple[str, bytes]]) -> bytes:
    """Pack (arcname, data) pairs into a deterministic ZIP archive."""
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, mode="w", compression=zipfile.ZIP_DEFLATED, compresslevel=6) as zf:
        for name, data in sorted(entries, key=lambda item: item[0]):
            info = zipfile.ZipInfo(filename=name, date_time=FIXED_ZIP_TIME)
            info.compress_type = zipfile.ZIP_DEFLATED
            info.create_system = 3
            info.external_attr = FIXED_EXTERNAL_ATTR
            zf.writestr(info, data)
    return buf.getvalue()


def generate_custom_xml_docx() -> bytes:
    """Generate docx.customXml.1: document referencing customXml/item1.xml."""
    content_types = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        '<Default Extension="xml" ContentType="application/xml"/>'
        '<Override PartName="/word/document.xml" '
        'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        '<Override PartName="/customXml/itemProps1.xml" '
        'ContentType="application/vnd.openxmlformats-officedocument.customXmlProperties+xml"/>'
        '</Types>'
    ).encode("utf-8")

    root_rels = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        '<Relationship Id="rId1" '
        'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" '
        'Target="word/document.xml"/>'
        '</Relationships>'
    ).encode("utf-8")

    document_xml = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        '<w:body>'
        '<w:p><w:r><w:t>Custom XML Corpus Fixture</w:t></w:r></w:p>'
        '<w:sectPr/>'
        '</w:body>'
        '</w:document>'
    ).encode("utf-8")

    document_rels = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        '<Relationship Id="rIdCustom1" '
        'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/customXml" '
        'Target="../customXml/item1.xml"/>'
        '</Relationships>'
    ).encode("utf-8")

    custom_item1 = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<record xmlns="urn:vaulter:corpus">'
        '<id>CX-01</id>'
        '<status>approved</status>'
        '</record>'
    ).encode("utf-8")

    custom_props1 = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<ds:datastoreItem ds:itemID="{00000000-0000-4000-8000-000000000001}" '
        'xmlns:ds="http://schemas.openxmlformats.org/officeDocument/2006/customXml">'
        '<ds:schemaRefs>'
        '<ds:schemaRef ds:uri="urn:vaulter:corpus"/>'
        '</ds:schemaRefs>'
        '</ds:datastoreItem>'
    ).encode("utf-8")

    custom_rels = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        '<Relationship Id="rIdProps1" '
        'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/customXmlProps" '
        'Target="itemProps1.xml"/>'
        '</Relationships>'
    ).encode("utf-8")

    return build_deterministic_zip(
        [
            ("[Content_Types].xml", content_types),
            ("_rels/.rels", root_rels),
            ("word/document.xml", document_xml),
            ("word/_rels/document.xml.rels", document_rels),
            ("customXml/item1.xml", custom_item1),
            ("customXml/itemProps1.xml", custom_props1),
            ("customXml/_rels/item1.xml.rels", custom_rels),
        ]
    )


def generate_alt_chunk_docx() -> bytes:
    """Generate docx.altChunk.1: document containing w:altChunk referencing word/afchunk.html."""
    content_types = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        '<Default Extension="xml" ContentType="application/xml"/>'
        '<Default Extension="html" ContentType="text/html"/>'
        '<Override PartName="/word/document.xml" '
        'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        '</Types>'
    ).encode("utf-8")

    root_rels = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        '<Relationship Id="rId1" '
        'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" '
        'Target="word/document.xml"/>'
        '</Relationships>'
    ).encode("utf-8")

    document_xml = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
        'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        '<w:body>'
        '<w:p><w:r><w:t>Before AltChunk</w:t></w:r></w:p>'
        '<w:altChunk r:id="rIdAlt1"/>'
        '<w:sectPr/>'
        '</w:body>'
        '</w:document>'
    ).encode("utf-8")

    document_rels = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        '<Relationship Id="rIdAlt1" '
        'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/aFChunk" '
        'Target="afchunk.html"/>'
        '</Relationships>'
    ).encode("utf-8")

    afchunk_html = (
        '<!DOCTYPE html><html><head><meta charset="utf-8"/></head>'
        '<body><p>Embedded chunk content</p></body></html>'
    ).encode("utf-8")

    return build_deterministic_zip(
        [
            ("[Content_Types].xml", content_types),
            ("_rels/.rels", root_rels),
            ("word/document.xml", document_xml),
            ("word/_rels/document.xml.rels", document_rels),
            ("word/afchunk.html", afchunk_html),
        ]
    )


DOCUMENT_GENERATORS: Dict[str, callable] = {
    "docx.customXml.1": generate_custom_xml_docx,
    "docx.altChunk.1": generate_alt_chunk_docx,
}
