# Liste recommandée des extensions à exclure

La liste est préchargée lors de la première initialisation, mais le filtre est désactivé par défaut. Les extensions ne sont exclues du streaming que lorsque l’administrateur active explicitement l’option « Exclure les documents bureautiques du streaming ».

```text
.doc
.docx
.docm
.dot
.dotx
.dotm
.odt
.ott
.rtf
.pdf
.xls
.xlsx
.xlsm
.xlsb
.xlt
.xltx
.ods
.ots
.csv
.ppt
.pptx
.pptm
.pps
.ppsx
.pot
.potx
.odp
.otp
.txt
.md
.epub
.odg
```

## Règles

- La comparaison est insensible à la casse.
- Seule l'extension finale est comparée : `rapport.final.DOCX` est exclu comme `.docx`.
- Un fichier sans extension ou au nom ambigu reste sur le traitement natif.
- Un MIME type documentaire connu issu des métadonnées serveur apporte une protection complémentaire lorsque le filtre est actif.
- La liste est modifiable depuis l'administration, une extension par ligne.
- Le bouton de restauration rétablit uniquement la liste initiale et ne modifie pas l’état de la case à cocher.
- Désactiver le filtre désactive aussi la défense MIME associée. Si le relais est activé séparément, une extension qui n'est plus exclue peut devenir admissible au streaming, sous réserve que son stockage soit fédéré et que les plages distantes soient correctement vérifiées.

Le dépôt Euro-Office confirme une prise en charge documentaire plus large que cette liste initiale. La liste ici reprend exactement les extensions exigées dans le cahier des charges ; les administrateurs peuvent ajouter les formats supplémentaires de leur environnement.

## Vérification

Le test `php tests/run.php` vérifie DOC/DOCX/PDF/XLSX/PPTX/ODT via la liste générale, les majuscules, les noms avec plusieurs points, les noms sans extension, l'ajout et le retrait d'extensions et la détection MIME. Il ne remplace pas un test fonctionnel d'ouverture Euro-Office dans Nextcloud.
