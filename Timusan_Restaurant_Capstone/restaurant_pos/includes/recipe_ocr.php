<?php
function recipe_ocr_normalize_name($name){
  $name=strtolower(trim((string)$name));
  $name=preg_replace('/\s+/u',' ',$name);
  return rtrim($name," \t\n\r\0\x0B:;,.!?");
}
function recipe_ocr_normalize_unit($unit){
  $unit=strtolower(trim((string)$unit));
  $unit=preg_replace('/\s+/u',' ',$unit);
  $aliases=[
    '9'=>'g',
    'gq'=>'g',
    'mil'=>'ml',
    'gram'=>'g','grams'=>'g','gr'=>'g',
    'kilogram'=>'kg','kilograms'=>'kg',
    'milliliter'=>'ml','milliliters'=>'ml','millilitre'=>'ml','millilitres'=>'ml',
    'liter'=>'l','liters'=>'l','litre'=>'l','litres'=>'l',
    'pc'=>'pcs','pcs'=>'pcs','pes'=>'pcs','piece'=>'pcs','pieces'=>'pcs','each'=>'pcs','ea'=>'pcs',
    'tablespoon'=>'tbsp','tablespoons'=>'tbsp',
    'teaspoon'=>'tsp','teaspoons'=>'tsp',
    'cups'=>'cup','ounce'=>'oz','ounces'=>'oz'
  ];
  return $aliases[$unit]??$unit;
}
function recipe_ocr_is_table_header($line){
  return preg_match('/\Aingredients?(?:\s+name)?\s+unit\s+quantity(?:\s+per\s+serving)?\z/i',recipe_ocr_normalize_name($line))===1;
}
function recipe_ocr_is_section_heading($line){
  return preg_match('/\A\d+\.\s*(?:main|optional)\s+ingredients?\z/i',recipe_ocr_normalize_name($line))===1;
}
function recipe_ocr_parse_line($line){
  $line=trim((string)$line);
  $line=preg_replace('/\A(?:[-*]|\d+[.)])\s*/u','',$line);
  $amount='(\d+(?:[.,]\d+)?)';
  $unit='([[:alpha:]]+(?:\s+[[:alpha:]]+)?)';
  if(preg_match('/\A(.+?)(?:\s*[:=]\s*|\s+[-\x{2013}\x{2014}]\s+|\s+)'.$amount.'\s*'.$unit.'\s*\z/u',$line,$matches)){
    $name=trim($matches[1]);
    $quantity=(float)str_replace(',','.',$matches[2]);
    $measure=$matches[3];
  } elseif(preg_match('/\A'.$amount.'\s*'.$unit.'\s+(.+)\z/u',$line,$matches)){
    $quantity=(float)str_replace(',','.',$matches[1]);
    $measure=$matches[2];
    $name=trim($matches[3]);
  } elseif(preg_match('/\A(.+)\s+([[:alpha:]]+)\s+'.$amount.'\s*\z/u',$line,$matches)){
    $measure=recipe_ocr_normalize_unit($matches[2]);
    if(!in_array($measure,['g','kg','mg','ml','l','pcs','tbsp','tsp','cup','oz','lb','cl','pinch','dash'],true)){ return null; }
    $name=trim($matches[1]);
    $quantity=(float)str_replace(',','.',$matches[3]);
  } else {
    return null;
  }
  $name=trim($name," \t\n\r\0\x0B:;,.!?-");
  if($name==='' || $quantity<0.0001 || $quantity>99999999.9999){ return null; }
  return ['name'=>$name,'quantity'=>$quantity,'unit'=>recipe_ocr_normalize_unit($measure)];
}
function recipe_ocr_preprocess_image($imagePath){
  if(!extension_loaded('gd')){
    throw new RuntimeException('The PHP GD extension is required for image preprocessing. Enable GD in XAMPP and restart Apache.');
  }
  $imageData=file_get_contents($imagePath);
  if($imageData===false){ throw new RuntimeException('The uploaded image could not be opened for OCR.'); }
  $source=@imagecreatefromstring($imageData);
  if($source===false){ throw new RuntimeException('The uploaded image could not be decoded for OCR.'); }
  $sourceWidth=imagesx($source);
  $sourceHeight=imagesy($source);
  $scale=min(3,3000/max($sourceWidth,$sourceHeight));
  $targetWidth=max(1,(int)round($sourceWidth*$scale));
  $targetHeight=max(1,(int)round($sourceHeight*$scale));
  $prepared=imagecreatetruecolor($targetWidth,$targetHeight);
  if($prepared===false){
    imagedestroy($source);
    throw new RuntimeException('The uploaded image could not be prepared for OCR.');
  }
  $white=imagecolorallocate($prepared,255,255,255);
  imagefill($prepared,0,0,$white);
  imagecopyresampled($prepared,$source,0,0,0,0,$targetWidth,$targetHeight,$sourceWidth,$sourceHeight);
  $cornerBrightness=0;
  foreach([[0,0],[$sourceWidth-1,0],[0,$sourceHeight-1],[$sourceWidth-1,$sourceHeight-1]] as $point){
    $pixel=imagecolorat($source,$point[0],$point[1]);
    $cornerBrightness+=(($pixel>>16&255)+($pixel>>8&255)+($pixel&255))/3;
  }
  if($cornerBrightness/4<120){ imagefilter($prepared,IMG_FILTER_NEGATE); }
  $temporaryPath=tempnam(sys_get_temp_dir(),'recipe_ocr_');
  if($temporaryPath===false){
    imagedestroy($prepared);
    imagedestroy($source);
    throw new RuntimeException('A temporary image could not be created for OCR.');
  }
  try{
    if(!imagepng($prepared,$temporaryPath)){ throw new RuntimeException('The uploaded image could not be prepared for OCR.'); }
  } catch(Throwable $error){
    @unlink($temporaryPath);
    throw $error;
  } finally{
    imagedestroy($prepared);
    imagedestroy($source);
  }
  return $temporaryPath;
}
function recipe_ocr_find_tesseract(){
  $candidates=[];
  $configured=getenv('TESSERACT_PATH');
  if($configured!==false && $configured!==''){ $candidates[]=$configured; }
  foreach(['ProgramFiles','ProgramFiles(x86)','LOCALAPPDATA'] as $environmentName){
    $base=getenv($environmentName);
    if($base!==false && $base!==''){
      $suffix=$environmentName==='LOCALAPPDATA'?'\\Programs\\Tesseract-OCR\\tesseract.exe':'\\Tesseract-OCR\\tesseract.exe';
      $candidates[]=$base.$suffix;
    }
  }
  $path=getenv('PATH');
  if($path!==false){
    foreach(explode(PATH_SEPARATOR,$path) as $directory){
      if($directory!==''){ $candidates[]=rtrim($directory,'\\/').'\\tesseract.exe'; }
    }
  }
  foreach(array_unique($candidates) as $candidate){
    if(is_file($candidate)){ return $candidate; }
  }
  return null;
}
