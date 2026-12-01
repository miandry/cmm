#!/usr/bin/env python3
"""Convertit le registre Excel Vonjy Aina (feuille Feuil1, colonnes A-P) en CSV UTF-8.

Usage : python3 xlsx_to_csv.py "VONJY AINA.xlsx" registre.csv
Nécessite openpyxl (pip install openpyxl).
"""
import csv
import sys

import openpyxl

src, dst = sys.argv[1], sys.argv[2]
wb = openpyxl.load_workbook(src, read_only=True, data_only=True)
ws = wb["Feuil1"] if "Feuil1" in wb.sheetnames else wb.worksheets[0]
n = 0
with open(dst, "w", newline="", encoding="utf-8") as f:
    w = csv.writer(f)
    for row in ws.iter_rows(max_col=16, values_only=True):
        w.writerow(["" if v is None else v for v in row])
        n += 1
print(f"{n} lignes écrites dans {dst}")
